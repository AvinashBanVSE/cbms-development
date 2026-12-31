<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\AuthenticatedProviderCallbackEvidence;
use App\Application\Communication\ChannelCatalogueStore;
use App\Application\Communication\ChannelQualificationObservation;
use App\Application\Communication\ChannelQualificationProbe;
use App\Application\Communication\ChannelQualificationRequest;
use App\Application\Communication\ChannelQualificationResult;
use App\Application\Communication\DatabaseNotificationPolicyChannelBindingResolver;
use App\Application\Communication\NotificationDeliveryAttemptOutcome;
use App\Application\Communication\NotificationDeliveryAttemptState;
use App\Application\Communication\NotificationDeliveryEvidenceType;
use App\Application\Communication\NotificationDeliveryLedger;
use App\Application\Communication\NotificationDeliveryRetryPolicy;
use App\Application\Communication\NotificationDeliveryState;
use App\Application\Communication\NotificationIntentState;
use App\Application\Communication\NotificationProviderEmailCallbackWorker;
use App\Application\Communication\NotificationPolicyChannelBinding;
use App\Application\Communication\NotificationTimingLedger;
use App\Application\Communication\ProviderAdapterCapability;
use App\Application\Communication\ProviderAdapterDefinition;
use App\Application\Communication\ProviderAdapterRegistry;
use App\Application\Communication\ProviderChannel;
use App\Application\Communication\ProviderEmailCallbackAdapter;
use App\Application\Communication\ProviderEmailCallbackRequest;
use App\Application\Communication\ProviderEmailEvidenceResult;
use App\Application\Communication\ProviderEmailEvidenceState;
use App\Application\Communication\ProviderEmailSubmissionResult;
use App\Application\Communication\ProviderEmailSubmissionState;
use App\Application\Communication\ProviderRouteSelectionCandidate;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class NotificationDeliveryLedgerTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_delivery_materialization_rejects_invalid_reference_identifier_key_and_reason_values(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $cases = [
            ['recipient-reference', 'Invalid Purpose', 'email', 'valid-key', 'valid reason',
                'Notification delivery purpose is unavailable.'],
            [' recipient-reference', 'account.security', 'email', 'valid-key-2', 'valid reason',
                'Notification delivery recipient is unavailable.'],
            ['recipient-reference', 'account.security', 'email', '#invalid-key', 'valid reason',
                'Notification delivery idempotency key is unavailable.'],
            ['recipient-reference', 'account.security', 'email', 'valid-key-3', ' invalid reason',
                'Notification delivery operation reason is invalid.'],
            ['recipient-reference', 'account.security', 'email', 'valid-key-4', "line\nbreak",
                'Notification delivery operation reason is invalid.'],
            ['recipient-reference', 'account.security', 'email', 'valid-key-5', "line\rbreak",
                'Notification delivery operation reason is invalid.'],
            ['recipient-reference', 'account.security', 'email', 'valid-key-6', "nul\0byte",
                'Notification delivery operation reason is invalid.'],
        ];

        foreach ($cases as [$recipient, $purpose, $channel, $key, $reason, $message]) {
            try {
                DB::transaction(function () use ($ledger, $delivery, $actor, $recipient, $purpose, $channel, $key, $reason): void {
                    $ledger->materializePending($delivery, null, null, $recipient, $purpose, $channel,
                        $key, CarbonImmutable::now()->addHour(), $actor, $reason);
                });
                self::fail('Invalid notification delivery input was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
        }
    }

    public function test_delivery_identity_cannot_be_reused_with_a_different_idempotency_key(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        $this->expectExceptionMessage('Notification delivery identity already exists.');
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'identity-reuse-key-1', CarbonImmutable::now()->addHour(), $actor,
                'materialize identity reuse delivery');
            $ledger->materializePending($delivery, null, null, 'recipient-reference',
                'account.security', 'email', 'identity-reuse-key-2', CarbonImmutable::now()->addHour(), $actor,
                'reject identity reuse delivery');
        });
    }

    public function test_delivery_replay_rejects_changed_recipient_eligibility_context(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $validUntil = CarbonImmutable::now()->addHour();

        $this->expectExceptionMessage('Notification delivery idempotency binding conflicts.');
        DB::transaction(function () use ($ledger, $delivery, $actor, $validUntil): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'delivery-context-binding-key', $validUntil, $actor, 'materialize bound delivery',
                null, null, 'eligibility.fixture', 'main', 'portal.fixture');
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'delivery-context-binding-key', $validUntil, $actor, 'reject changed context replay',
                null, null, 'eligibility.fixture', 'main', 'different.portal.fixture');
        });
    }

    public function test_pending_delivery_suppression_persists_reason_and_history_atomically(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'suppression-reason-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize delivery for suppression');

            self::assertSame(2, $ledger->suppressPendingDelivery(
                $delivery, 1, 'consent_not_current', $actor, 'suppress after current consent check',
            ));

            $row = DB::table('communication_notification_deliveries')->where('id', $delivery->value)->first();
            self::assertSame(NotificationDeliveryState::Suppressed->value, $row->state);
            self::assertSame('consent_not_current', $row->suppression_reason);
            self::assertSame(2, (int) $row->revision);
            $history = DB::table('communication_notification_delivery_history')->where('delivery_id', $delivery->value)
                ->where('revision', 2)->first();
            self::assertNotNull($history);
            self::assertSame(NotificationDeliveryState::Suppressed->value, $history->to_state);
            self::assertSame('suppress after current consent check', $history->reason);
            $snapshot = json_decode($history->snapshot, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('consent_not_current', $snapshot['suppression_reason']);
        });
    }

    public function test_delivery_suppression_rejects_missing_reason_and_claimed_delivery(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        try {
            DB::transaction(function () use ($ledger, $delivery, $actor): void {
                $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                    'email', 'suppression-missing-reason-key', CarbonImmutable::now()->addHour(), $actor,
                    'materialize delivery without suppression reason');
                $ledger->suppressPendingDelivery($delivery, 1, ' ', $actor, 'reject missing suppression reason');
            });
            self::fail('A blank suppression reason was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Notification delivery suppression reason is unavailable.', $exception->getMessage());
        }

        $this->expectExceptionMessage('Pending notification delivery is unavailable or stale.');
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'suppression-claimed-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize delivery before claim');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(), 'claim before suppression');
            $ledger->suppressPendingDelivery($delivery, 2, 'consent_not_current', $actor,
                'reject suppression after claim');
        });
    }

    public function test_generic_transition_cannot_suppress_without_a_suppression_reason(): void
    {
        $this->expectExceptionMessage('Notification delivery suppression requires an explicit suppression reason.');
        DB::transaction(function (): void {
            (new NotificationDeliveryLedger)->transitionDelivery(
                CanonicalIdentifier::generate(), 1, NotificationDeliveryState::Suppressed,
                CanonicalIdentifier::generate(), 'reject unqualified suppression',
            );
        });
    }

    public function test_provider_dispatch_and_evidence_snapshots_preserve_exact_non_secret_bindings(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $contextId = CanonicalIdentifier::generate();
        $connectionId = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            $contextId, 1, 3, $connectionId, 4,
            'credential.reference', 5, 'sender.reference',
        );

        DB::transaction(function () use ($ledger, $delivery, $actor, $contextId, $connectionId, $route): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'snapshot-bindings-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize snapshot bindings', null, null, 'eligibility.fixture', 'main', 'portal.fixture');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim snapshot bindings');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare snapshot bindings', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin snapshot bindings');

            self::assertSame([
                'attempt_reference' => 'notification-attempt.'.$attempt->value,
                'idempotency_key' => 'notification_delivery_'.$delivery->value.'_1',
                'delivery_id' => $delivery->value, 'channel' => 'email', 'purpose' => 'account.security',
                'recipient_reference' => 'recipient-reference',
                'recipient_endpoint_reference' => null,
                'recipient_eligibility_evidence_reference' => 'eligibility.fixture',
                'recipient_context_kind' => 'main', 'recipient_context_reference' => 'portal.fixture',
                'recipient_consumer_reference' => null,
                'source_occurrence_id' => null, 'policy_version_id' => null,
                'route_reference' => $route->route->value,
                'route_version' => 3, 'route_context_kind' => 'main', 'route_context_id' => $contextId->value,
                'connection_reference' => $connectionId->value, 'connection_version' => 4,
                'credential_reference' => 'credential.reference', 'credential_generation' => 5,
                'sender_identity_reference' => 'sender.reference',
            ], $ledger->providerDispatchSnapshot($attempt, 2, 2, $actor));

            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence,
                $actor, 'await snapshot evidence');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence,
                null, $actor, 'await snapshot evidence attempt');

            self::assertSame([
                'attempt_reference' => 'notification-attempt.'.$attempt->value,
                'attempt_revision' => 3, 'delivery_revision' => 3,
                'recipient_reference' => 'recipient-reference',
                'connection_reference' => $connectionId->value, 'connection_version' => 4,
                'credential_reference' => 'credential.reference', 'credential_generation' => 5,
            ], $ledger->providerEvidenceSnapshot($attempt));
        });
    }

    public function test_materialization_claim_and_attempt_boundary_are_durable_and_idempotent(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $validUntil = CarbonImmutable::now()->addHour();
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'delivery-key-1', $validUntil, $actor, 'materialize notification');
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'delivery-key-1', $validUntil, $actor, 'replay notification');
            self::assertSame(2, $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(), 'claim notification'));
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare notification attempt');
            self::assertSame(2, $ledger->beginAttempt($attempt, 1, $actor, 'begin notification attempt'));
            self::assertSame(3, $ledger->transitionAttempt($attempt, 2,
                NotificationDeliveryAttemptState::AwaitingEvidence, NotificationDeliveryAttemptOutcome::AcceptedWithoutConfirmation,
                $actor, 'await notification evidence'));
            self::assertSame(1, DB::table('communication_notification_deliveries')->where('id', $delivery->value)->count());
            self::assertSame(1, DB::table('communication_notification_delivery_attempts')->where('delivery_id', $delivery->value)->count());
        });
    }

    public function test_delivery_materialization_replay_rejects_a_changed_validity_boundary(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $validUntil = CarbonImmutable::now()->addHour();
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'delivery-validity-binding-key', $validUntil, $actor,
                'materialize validity-bound delivery');
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'delivery-validity-binding-key', $validUntil->addMinute(), $actor,
                'reject changed validity-bound replay');
        });
    }

    public function test_terminal_delivery_and_attempt_transitions_are_rejected(): void
    {
        self::assertFalse(NotificationDeliveryState::Completed->allowsTransitionTo(NotificationDeliveryState::Pending));
        self::assertFalse(NotificationDeliveryAttemptState::Closed->allowsTransitionTo(NotificationDeliveryAttemptState::Dispatching));
        $this->expectException(InvalidArgumentException::class);
        (new NotificationDeliveryLedger)->transitionAttempt(
            CanonicalIdentifier::generate(), 1, NotificationDeliveryAttemptState::Closed, null,
            CanonicalIdentifier::generate(), 'invalid terminal attempt');
    }

    public function test_pending_delivery_with_residual_claim_metadata_cannot_be_claimed(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $staleWorker = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor, $staleWorker): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'residual-delivery-claim-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize residual claim delivery');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)->update([
                'claimed_by' => $staleWorker->value, 'claimed_until' => CarbonImmutable::now()->addMinute(),
            ]);
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'reject residual delivery claim');
        });
    }

    public function test_attempt_preparation_requires_a_live_delivery_claim(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-prepare-claim-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize expired prepare claim delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'create expired prepare claim');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['claimed_until' => CarbonImmutable::now()->subMinute()]);
            $ledger->prepareAttempt($delivery, 2, $actor, 'reject expired prepare claim');
        });
    }

    public function test_attempt_begin_requires_a_live_delivery_claim(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-begin-claim-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize expired begin claim delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'create begin claim');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare begin claim attempt');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['claimed_until' => CarbonImmutable::now()->subMinute()]);
            $ledger->beginAttempt($attempt, 1, $actor, 'reject expired begin claim');
        });
    }

    public function test_delivery_materialization_persists_the_exact_selected_channel_contract_for_a_processing_intent(): void
    {
        $timing = new NotificationTimingLedger;
        $ledger = new NotificationDeliveryLedger;
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($timing, $ledger, $occurrence, $intent, $policy, $delivery, $actor): void {
            $timing->materializeOccurrence($occurrence, $policy, 'bound-schedule-key',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $actor,
                'materialize bound occurrence');
            $timing->claimOccurrence($occurrence, $actor, CarbonImmutable::now()->addMinute(),
                'claim bound occurrence');
            $timing->materializeIntent($intent, $occurrence, $policy, 'account.security',
                'bound-intent-key', $actor, 'materialize bound intent');
            $timing->claimIntent($intent, $actor, CarbonImmutable::now()->addMinute(),
                'claim bound intent');
            $channel = $this->channelBinding();
            try {
                $ledger->materializePending($delivery, $occurrence, $policy, 'recipient-reference',
                    'account.security', 'email', 'bound-delivery-key', CarbonImmutable::now()->addHour(),
                    $actor, 'reject delivery without selected channel contract', $intent);
                self::fail('A processing intent created a delivery without channel contract evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification delivery channel contract binding is unavailable.', $exception->getMessage());
            }
            $ledger->materializePending($delivery, $occurrence, $policy, 'recipient-reference',
                'account.security', 'email', 'bound-delivery-key', CarbonImmutable::now()->addHour(),
                $actor, 'materialize bound delivery', $intent, $channel);
            $ledger->materializePending($delivery, $occurrence, $policy, 'recipient-reference',
                'account.security', 'email', 'bound-delivery-key', CarbonImmutable::now()->addHour(),
                $actor, 'materialize bound delivery', $intent, $channel);
            $stored = DB::table('communication_notification_deliveries')->where('id', $delivery->value)->first();
            self::assertSame($intent->value, $stored->source_intent_id);
            self::assertSame($channel->catalogue->value, $stored->channel_catalogue_id);
            self::assertSame($channel->contractVersion->value, $stored->channel_contract_version_id);
            self::assertSame($channel->contractRevision, (int) $stored->channel_contract_revision);
            self::assertSame($channel->generation, (int) $stored->channel_contract_generation);
        });
    }

    public function test_bound_delivery_claim_requires_a_completed_source_intent(): void
    {
        $timing = new NotificationTimingLedger;
        $ledger = new NotificationDeliveryLedger;
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($timing, $ledger, $occurrence, $intent, $policy, $delivery, $actor): void {
            $timing->materializeOccurrence($occurrence, $policy, 'claim-binding-schedule-key',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $actor,
                'materialize claim binding occurrence');
            $timing->claimOccurrence($occurrence, $actor, CarbonImmutable::now()->addMinute(),
                'claim claim binding occurrence');
            $timing->materializeIntent($intent, $occurrence, $policy, 'account.security',
                'claim-binding-intent-key', $actor, 'materialize claim binding intent');
            $timing->claimIntent($intent, $actor, CarbonImmutable::now()->addMinute(),
                'claim claim binding intent');
            $channel = $this->channelBinding();
            $ledger->materializePending($delivery, $occurrence, $policy, 'recipient-reference',
                'account.security', 'email', 'claim-binding-delivery-key', CarbonImmutable::now()->addHour(),
                $actor, 'materialize claim binding delivery', $intent, $channel);
            self::assertSame(NotificationIntentState::Processing->value,
                DB::table('communication_notification_intents')->where('id', $intent->value)->value('state'));
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'reject incomplete source intent claim');
        });
    }

    public function test_delivery_materialization_rejects_a_mismatched_intent_purpose(): void
    {
        $timing = new NotificationTimingLedger;
        $ledger = new NotificationDeliveryLedger;
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($timing, $ledger, $occurrence, $intent, $policy, $delivery, $actor): void {
            $timing->materializeOccurrence($occurrence, $policy, 'purpose-binding-schedule-key',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $actor,
                'materialize purpose binding occurrence');
            $timing->claimOccurrence($occurrence, $actor, CarbonImmutable::now()->addMinute(),
                'claim purpose binding occurrence');
            $timing->materializeIntent($intent, $occurrence, $policy, 'account.security',
                'purpose-binding-intent-key', $actor, 'materialize purpose binding intent');
            $timing->claimIntent($intent, $actor, CarbonImmutable::now()->addMinute(),
                'claim purpose binding intent');
            $channel = $this->channelBinding();
            $ledger->materializePending($delivery, $occurrence, $policy, 'recipient-reference',
                'account.communication', 'email', 'purpose-binding-delivery-key', CarbonImmutable::now()->addHour(),
                $actor, 'reject mismatched intent purpose', $intent, $channel);
        });
    }

    public function test_pending_delivery_expires_only_after_its_validity_boundary(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now()->addMinute();

        DB::transaction(function () use ($ledger, $delivery, $actor, $now): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-delivery-key', $now->subMinute(), $actor,
                'materialize expired delivery');
            self::assertSame(2, $ledger->expirePendingIfDue(
                $delivery, 1, $now, $actor, 'expire stale pending delivery',
            ));
            self::assertSame(NotificationDeliveryState::Expired->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            self::assertNull($ledger->expirePendingIfDue(
                $delivery, 2, $now, $actor, 'replay expired delivery',
            ));
        });
    }

    public function test_generic_delivery_transition_cannot_expire_before_its_validity_boundary(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'early-expiry-transition-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize early expiry transition delivery');
            $ledger->transitionDelivery($delivery, 1, NotificationDeliveryState::Expired,
                $actor, 'reject early expiry transition');
        });
    }

    public function test_pending_delivery_before_its_validity_boundary_remains_pending(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now();

        DB::transaction(function () use ($ledger, $delivery, $actor, $now): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'active-delivery-key', $now->addHour(), $actor,
                'materialize active delivery');
            self::assertNull($ledger->expirePendingIfDue(
                $delivery, 1, $now, $actor, 'retain active pending delivery',
            ));
            self::assertSame(NotificationDeliveryState::Pending->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
        });
    }

    public function test_claim_rejects_a_pending_delivery_after_its_validity_boundary(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-claim-admission-key', CarbonImmutable::now()->subMinute(), $actor,
                'materialize expired claim admission delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'reject expired claim admission');
        });
    }

    public function test_prepare_attempt_rejects_a_claimed_delivery_after_its_validity_boundary(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-prepare-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize expired prepare delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim prepare boundary delivery');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['valid_until' => CarbonImmutable::now()->subMinute()]);
            $ledger->prepareAttempt($delivery, 2, $actor, 'reject expired prepare attempt');
        });
    }

    public function test_begin_attempt_rejects_a_prepared_delivery_after_its_validity_boundary(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-begin-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize expired begin delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim begin boundary delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare begin boundary attempt');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['valid_until' => CarbonImmutable::now()->subMinute()]);
            $ledger->beginAttempt($attempt, 1, $actor, 'reject expired begin attempt');
        });
    }

    public function test_evidence_cannot_be_recorded_before_dispatch_begins(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'pre-dispatch-evidence-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize pre-dispatch evidence delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim pre-dispatch evidence delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare pre-dispatch evidence attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::DispatchSubmitted,
                'pre-dispatch-evidence', 'provider-message-pre-dispatch', CarbonImmutable::now(), $actor,
                'reject pre-dispatch evidence');
        });
    }

    public function test_terminal_outcome_cannot_close_without_matching_evidence(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'missing-terminal-evidence-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize missing terminal evidence delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim missing terminal evidence delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare missing terminal evidence attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin missing terminal evidence attempt');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::ConfirmedDelivered, $actor,
                'reject missing terminal evidence');
        });
    }

    public function test_delivery_cannot_enter_a_terminal_state_without_a_closed_attempt_and_matching_evidence(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'missing-delivery-terminal-evidence-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize missing delivery terminal evidence');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim missing delivery terminal evidence');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::Completed,
                $actor, 'reject direct delivery completion');
        });
    }

    public function test_provider_acceptance_without_delivery_confirmation_cannot_close_an_attempt(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'provider-accepted-awaiting-evidence-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize provider accepted delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim provider accepted delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare provider accepted attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin provider accepted attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderAccepted,
                'provider-accepted-evidence', 'provider-accepted-reference', CarbonImmutable::now(), $actor,
                'record provider acceptance');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::AcceptedWithoutConfirmation, $actor,
                'reject premature provider accepted closure');
        });
    }

    public function test_generic_delivery_transition_cannot_requeue_an_active_attempt(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'active-attempt-requeue-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize active attempt requeue delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim active attempt requeue delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare active attempt requeue attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin active attempt requeue attempt');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::Pending,
                $actor, 'reject generic active attempt requeue');
        });
    }

    public function test_evidence_rejects_a_provider_reference_mismatch_within_one_attempt(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'provider-reference-binding-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize provider reference binding delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim provider reference binding delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor,
                'prepare provider reference binding attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin provider reference binding attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderAccepted,
                'provider-binding-accepted', 'provider-reference-a', CarbonImmutable::now(), $actor,
                'record provider binding acceptance');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'provider-binding-delivered', 'provider-reference-b', CarbonImmutable::now(), $actor,
                'reject mismatched provider binding');
        });
    }

    public function test_attempt_close_rejects_conflicting_terminal_evidence_without_reconciliation(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'conflicting-close-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize conflicting close delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim conflicting close delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare conflicting close attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin conflicting close attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'conflicting-close-delivered', 'conflicting-close-provider', CarbonImmutable::now(), $actor,
                'record conflicting close delivery');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedNonDelivery,
                'conflicting-close-non-delivery', 'conflicting-close-provider', CarbonImmutable::now(), $actor,
                'record conflicting close non-delivery');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::ConfirmedDelivered, $actor,
                'reject conflicting terminal close');
        });
    }

    public function test_confirmed_evidence_reconciles_the_attempt_and_delivery_without_blind_retry(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'evidence-delivery-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize evidence delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim evidence delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare evidence attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin evidence attempt');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence,
                $actor, 'await delivery evidence');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence,
                null, $actor, 'await attempt evidence');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'provider-evidence-1', 'provider-message-1', CarbonImmutable::now(), $actor,
                'record confirmed delivery');
            $revisions = $ledger->reconcileAttemptEvidence($attempt, 3, 3, $actor,
                'reconcile confirmed delivery');
            self::assertSame(4, $revisions['attempt_revision']);
            self::assertSame(4, $revisions['delivery_revision']);
            self::assertSame(NotificationDeliveryAttemptState::Closed->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
            self::assertSame(NotificationDeliveryState::Completed->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
        });
    }

    public function test_external_terminal_evidence_requires_an_exact_provider_reference(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'provider-reference-required-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize provider reference delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim provider reference delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare provider reference attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'provider-reference-required-evidence', null, CarbonImmutable::now(), $actor,
                'reject unbound provider evidence');
        });
    }

    public function test_late_evidence_appends_without_reopening_a_closed_attempt_or_delivery(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'late-evidence-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize late evidence delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim late evidence delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare late evidence attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin late evidence attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'late-evidence-confirmed', 'provider-message-late', CarbonImmutable::now(), $actor,
                'record confirmed delivery before late evidence');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::ConfirmedDelivered, $actor,
                'close late evidence attempt');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::Completed, $actor,
                'complete late evidence delivery');

            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderAccepted,
                'late-evidence-accepted', 'provider-message-late', CarbonImmutable::now(), $actor,
                'append late provider acceptance evidence');

            self::assertSame(NotificationDeliveryAttemptState::Closed->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)
                    ->value('state'));
            self::assertSame(NotificationDeliveryState::Completed->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                    ->value('state'));
            self::assertSame(2, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->count());
        });
    }

    public function test_internal_persistence_evidence_cannot_be_bound_to_an_external_provider_reference(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'internal-evidence-reference-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize internal evidence delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim internal evidence delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare internal evidence attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::InternalPersistenceConfirmed,
                'internal-evidence-reference', 'unexpected-provider-reference', CarbonImmutable::now(), $actor,
                'reject provider-bound internal evidence');
        });
    }

    public function test_controlled_retry_requires_definite_rejection_evidence(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'retry-delivery-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize retry delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim retry delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare retry attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin retry attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderRejected,
                'provider-rejection-1', 'provider-message-2', CarbonImmutable::now(), $actor,
                'record provider rejection');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::ConfirmedRejected, $actor, 'close rejected attempt');
            self::assertSame(3, $ledger->requeueAfterDefiniteOutcome($delivery, 2,
                new NotificationDeliveryRetryPolicy(1, 60, 3600), $actor,
                'requeue after confirmed rejection'));
            self::assertSame(NotificationDeliveryState::Pending->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            self::assertNotNull(DB::table('communication_notification_deliveries')
                ->where('id', $delivery->value)->value('next_retry_at'));
            try {
                $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                    'attempt before persisted retry time');
                self::fail('A scheduled retry was claimable before its due time.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Pending notification delivery is unavailable.', $exception->getMessage());
            }
        });
    }

    public function test_controlled_retry_does_not_reopen_a_terminal_failed_delivery(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'retry-failed-provider-delivery-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize provider rejection retry delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim provider rejection retry delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare provider rejection attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin provider rejection attempt');
            $attemptReference = DB::table('communication_notification_delivery_attempts')
                ->where('id', $attempt->value)->value('attempt_reference');
            self::assertIsString($attemptReference);
            $ledger->recordProviderEmailSubmission($attemptReference,
                new ProviderEmailSubmissionResult(ProviderEmailSubmissionState::Rejected, 550),
                CarbonImmutable::now(), $actor, 'record definite provider rejection');

            self::assertSame(NotificationDeliveryState::Failed->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            try {
                $ledger->requeueAfterDefiniteOutcome($delivery, 3,
                    new NotificationDeliveryRetryPolicy(1, 60, 3600), $actor, 'reject terminal retry');
                self::fail('A terminal failed delivery was reopened by retry.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification delivery is unavailable or stale for controlled retry.',
                    $exception->getMessage());
            }
            self::assertSame(NotificationDeliveryState::Failed->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            self::assertNull(DB::table('communication_notification_deliveries')
                ->where('id', $delivery->value)->value('next_retry_at'));
        });
    }

    public function test_controlled_retry_fails_closed_after_the_policy_age_bound(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'retry-age-bound-key', CarbonImmutable::now()->addDay(), $actor,
                'materialize age-bounded retry delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(), 'claim delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare delivery attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin delivery attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderRejected,
                'retry-age-bound-rejection', 'provider-message-age-bound', CarbonImmutable::now(), $actor,
                'record definite provider rejection');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::ConfirmedRejected, $actor, 'close rejected attempt');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['created_at' => CarbonImmutable::now()->subHours(2)]);

            self::assertSame(3, $ledger->requeueAfterDefiniteOutcome($delivery, 2,
                new NotificationDeliveryRetryPolicy(1, 60, 3600), $actor, 'enforce retry age bound'));
        });

        self::assertSame(NotificationDeliveryState::Failed->value,
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
        self::assertNull(DB::table('communication_notification_deliveries')
            ->where('id', $delivery->value)->value('next_retry_at'));
    }

    public function test_controlled_retry_expires_delivery_instead_of_requeueing_past_its_validity_boundary(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-controlled-retry-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize expired controlled retry delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim expired controlled retry delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare expired controlled retry attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin expired controlled retry attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderRejected,
                'expired-controlled-retry-rejection', 'provider-message-expired', CarbonImmutable::now(), $actor,
                'record expired controlled retry rejection');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::ConfirmedRejected, $actor,
                'close expired controlled retry attempt');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['valid_until' => CarbonImmutable::now()->subMinute()]);

            self::assertSame(3, $ledger->requeueAfterDefiniteOutcome($delivery, 2,
                new NotificationDeliveryRetryPolicy(1, 60, 3600), $actor,
                'expire controlled retry after validity boundary'));
            self::assertSame(NotificationDeliveryState::Expired->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
        });
    }

    public function test_controlled_retry_rejects_conflicting_terminal_evidence(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'conflicting-retry-delivery-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize conflicting retry delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim conflicting retry delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare conflicting retry attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin conflicting retry attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderRejected,
                'conflicting-retry-rejection', 'provider-message-conflict', CarbonImmutable::now(), $actor,
                'record rejection evidence');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'conflicting-retry-delivery', 'provider-message-conflict', CarbonImmutable::now(), $actor,
                'record conflicting delivery evidence');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::ConfirmedRejected, $actor,
                'close conflicting retry attempt');
            $ledger->requeueAfterDefiniteOutcome($delivery, 2, new NotificationDeliveryRetryPolicy(1, 60, 3600), $actor,
                'reject conflicting retry evidence');
        });
    }

    public function test_controlled_retry_rejects_not_dispatched_with_any_evidence(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'not-dispatched-evidence-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize not dispatched evidence delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim not dispatched evidence delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare not dispatched evidence attempt');
            $ledger->transitionAttempt($attempt, 1, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::NotDispatched, $actor,
                'close not dispatched evidence attempt');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::DispatchSubmitted,
                'unexpected-dispatch', 'provider-message-unexpected', CarbonImmutable::now(), $actor,
                'record unexpected dispatch evidence');
            $ledger->requeueAfterDefiniteOutcome($delivery, 2, new NotificationDeliveryRetryPolicy(1, 60, 3600), $actor,
                'reject not dispatched evidence');
        });
    }

    public function test_retry_is_disabled_by_default_and_a_configured_limit_is_enforced(): void
    {
        self::assertFalse((new NotificationDeliveryRetryPolicy)->allowsRetryAfterAttempt(1));
        self::assertTrue((new NotificationDeliveryRetryPolicy(1, 60, 3600))->allowsRetryAfterAttempt(1));
        self::assertFalse((new NotificationDeliveryRetryPolicy(1, 60, 3600))->allowsRetryAfterAttempt(2));
        $this->expectExceptionMessage('Notification delivery retry policy does not admit another attempt.');

        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'disabled-retry-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize disabled retry delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim disabled retry delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare disabled retry attempt');
            $ledger->transitionAttempt($attempt, 1, NotificationDeliveryAttemptState::Closed,
                NotificationDeliveryAttemptOutcome::NotDispatched, $actor, 'close not dispatched attempt');
            $ledger->requeueAfterDefiniteOutcome($delivery, 2, new NotificationDeliveryRetryPolicy, $actor,
                'disabled retry must remain pending controlled work');
        });
    }

    public function test_attempt_route_binding_accepts_only_an_admitted_candidate_for_the_delivery_context(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 1, CanonicalIdentifier::generate(), 1,
            'credential.reference', 1, 'sender.reference',
        );
        DB::transaction(function () use ($ledger, $delivery, $actor, $route): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'route-delivery-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize route delivery', null, null, 'eligibility.fixture', 'main', 'portal.fixture');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim route delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare admitted route attempt', $route);
            self::assertSame($route->route->value, DB::table('communication_notification_delivery_attempts')
                ->where('id', $attempt->value)->value('route_reference'));
            self::assertSame($route->contextKind, DB::table('communication_notification_delivery_attempts')
                ->where('id', $attempt->value)->value('route_context_kind'));
            self::assertSame($route->contextId->value, DB::table('communication_notification_delivery_attempts')
                ->where('id', $attempt->value)->value('route_context_id'));
            self::assertSame($route->connectionId?->value, DB::table('communication_notification_delivery_attempts')
                ->where('id', $attempt->value)->value('connection_reference'));
            self::assertSame($route->credentialReference, DB::table('communication_notification_delivery_attempts')
                ->where('id', $attempt->value)->value('credential_reference'));
            self::assertSame($route->senderIdentityReference, DB::table('communication_notification_delivery_attempts')
                ->where('id', $attempt->value)->value('sender_identity_reference'));
            $ledger->beginAttempt($attempt, 1, $actor, 'begin route snapshot attempt');
            $snapshot = $ledger->providerDispatchSnapshot($attempt, 2, 2, $actor);
            self::assertSame('notification-attempt.'.$attempt->value, $snapshot['attempt_reference']);
            self::assertSame('eligibility.fixture', $snapshot['recipient_eligibility_evidence_reference']);
            self::assertSame('main', $snapshot['recipient_context_kind']);
            self::assertSame('portal.fixture', $snapshot['recipient_context_reference']);
            self::assertSame($route->route->value, $snapshot['route_reference']);
            self::assertSame($route->routeVersion, $snapshot['route_version']);
            self::assertSame($route->connectionId?->value, $snapshot['connection_reference']);
            self::assertSame($route->credentialReference, $snapshot['credential_reference']);
            self::assertSame($route->credentialGeneration, $snapshot['credential_generation']);
        });
    }

    public function test_authenticated_provider_callback_is_bound_and_deduplicated_by_connection_event(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $connection = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 1, $connection, 7,
            'credential.callback', 4, 'sender.callback',
        );
        $observedAt = CarbonImmutable::now()->subSeconds(3);
        DB::transaction(function () use ($ledger, $delivery, $actor, $connection, $route, $observedAt): void {
            $ledger->materializePending($delivery, null, null, 'recipient-callback', 'account.security',
                'email', 'callback-delivery-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize callback delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(), 'claim callback delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare callback attempt', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin callback attempt');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence,
                $actor, 'await callback evidence');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence,
                null, $actor, 'await callback attempt evidence');
            $callback = new AuthenticatedProviderCallbackEvidence(
                $connection->value, 7, 'provider-event.1', 'notification-attempt.'.$attempt->value,
                hash('sha256', '{"status":"delivered"}'), NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'provider-message.1', $observedAt,
            );

            self::assertTrue($ledger->recordAuthenticatedProviderCallback(
                $callback, $actor, 'record authenticated callback',
            ));
            self::assertFalse($ledger->recordAuthenticatedProviderCallback(
                $callback, $actor, 'replay authenticated callback',
            ));
            self::assertSame(1, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->count());
        });
    }

    public function test_callback_worker_authenticates_provider_input_before_recording_and_deduplicates_replay(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $connection = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 1, $connection, 7,
            'credential.callback.worker', 4, 'sender.callback.worker',
        );
        $attempt = DB::transaction(function () use ($ledger, $delivery, $actor, $connection, $route): CanonicalIdentifier {
            $ledger->materializePending($delivery, null, null, 'recipient-callback-worker', 'account.security',
                'email', 'callback-worker-delivery-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize callback worker delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(), 'claim callback worker delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare callback worker attempt', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin callback worker attempt');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence,
                $actor, 'await callback worker evidence');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence,
                null, $actor, 'await callback worker attempt evidence');

            return $attempt;
        });
        $adapter = new class($connection, $attempt) implements ProviderEmailCallbackAdapter
        {
            public function __construct(
                private readonly CanonicalIdentifier $connection,
                private readonly CanonicalIdentifier $attempt,
            ) {}

            public function identity(): string { return 'callback.fixture'; }

            public function version(): int { return 1; }

            public function authenticateAndInterpret(ProviderEmailCallbackRequest $request): AuthenticatedProviderCallbackEvidence
            {
                return new AuthenticatedProviderCallbackEvidence(
                    $this->connection->value, 7, 'provider-event.worker-1',
                    'notification-attempt.'.$this->attempt->value, hash('sha256', $request->rawBody),
                    NotificationDeliveryEvidenceType::ConfirmedDelivered, 'provider-message.worker-1',
                    CarbonImmutable::now('UTC'),
                );
            }
        };
        $adapters = new ProviderAdapterRegistry;
        $adapters->register(new ProviderAdapterDefinition(
            'callback.fixture', 1,
            [ProviderChannel::Email->value => [ProviderAdapterCapability::AuthenticatedCallback]],
            emailCallbackAdapter: $adapter,
        ));
        $worker = new NotificationProviderEmailCallbackWorker($adapters, $ledger, $actor);
        $request = new ProviderEmailCallbackRequest(
            $connection->value, 7, '{"status":"delivered"}', ['x-signature' => 'synthetic-test-signature'],
        );

        self::assertTrue($worker->accept('callback.fixture', 1, $request, 'record authenticated callback worker result'));
        self::assertFalse($worker->accept('callback.fixture', 1, $request, 'replay authenticated callback worker result'));
        self::assertSame(1, DB::table('communication_notification_delivery_evidence')
            ->where('attempt_id', $attempt->value)->count());
    }

    public function test_callback_worker_rejects_authenticated_evidence_for_different_payload(): void
    {
        $connection = CanonicalIdentifier::generate();
        $attempt = CanonicalIdentifier::generate();
        $adapter = new class($connection, $attempt) implements ProviderEmailCallbackAdapter
        {
            public function __construct(
                private readonly CanonicalIdentifier $connection,
                private readonly CanonicalIdentifier $attempt,
            ) {}

            public function identity(): string { return 'callback.fixture'; }

            public function version(): int { return 1; }

            public function authenticateAndInterpret(ProviderEmailCallbackRequest $request): AuthenticatedProviderCallbackEvidence
            {
                return new AuthenticatedProviderCallbackEvidence(
                    $this->connection->value, 7, 'provider-event.worker-2',
                    'notification-attempt.'.$this->attempt->value, hash('sha256', 'different-payload'),
                    NotificationDeliveryEvidenceType::ConfirmedDelivered, 'provider-message.worker-2',
                    CarbonImmutable::now('UTC'),
                );
            }
        };
        $adapters = new ProviderAdapterRegistry;
        $adapters->register(new ProviderAdapterDefinition(
            'callback.fixture', 1,
            [ProviderChannel::Email->value => [ProviderAdapterCapability::AuthenticatedCallback]],
            emailCallbackAdapter: $adapter,
        ));
        $worker = new NotificationProviderEmailCallbackWorker(
            $adapters, new NotificationDeliveryLedger, CanonicalIdentifier::generate(),
        );
        $request = new ProviderEmailCallbackRequest(
            $connection->value, 7, '{"status":"delivered"}', ['x-signature' => 'synthetic-test-signature'],
        );

        $this->expectExceptionMessage('Provider Email callback authentication binding is unavailable.');
        $worker->accept('callback.fixture', 1, $request, 'reject mismatched callback bytes');
    }

    public function test_authenticated_provider_callback_rejects_connection_and_replay_conflicts(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $connection = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 1, $connection, 3,
            'credential.callback', 2, 'sender.callback',
        );

        DB::transaction(function () use ($ledger, $delivery, $actor, $connection, $route): void {
            $ledger->materializePending($delivery, null, null, 'recipient-callback-conflict', 'account.security',
                'email', 'callback-conflict-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize callback conflict delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(), 'claim callback conflict delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare callback conflict attempt', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin callback conflict attempt');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence,
                $actor, 'await callback conflict evidence');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence,
                null, $actor, 'await callback conflict attempt evidence');
            $callback = new AuthenticatedProviderCallbackEvidence(
                $connection->value, 3, 'provider-event.conflict', 'notification-attempt.'.$attempt->value,
                hash('sha256', '{"status":"delivered"}'), NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'provider-message.conflict', CarbonImmutable::now()->subSeconds(2),
            );
            self::assertTrue($ledger->recordAuthenticatedProviderCallback($callback, $actor, 'record callback conflict fixture'));

            try {
                $ledger->recordAuthenticatedProviderCallback(new AuthenticatedProviderCallbackEvidence(
                    $connection->value, 3, 'provider-event.conflict', $callback->attemptReference,
                    hash('sha256', '{"status":"not-delivered"}'), NotificationDeliveryEvidenceType::ConfirmedNonDelivery,
                    'provider-message.conflict', $callback->observedAt,
                ), $actor, 'reject changed callback replay');
                self::fail('A changed callback replay was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider callback replay conflicts.', $exception->getMessage());
            }

            try {
                $ledger->recordAuthenticatedProviderCallback(new AuthenticatedProviderCallbackEvidence(
                    $connection->value, 4, 'provider-event.foreign-version', $callback->attemptReference,
                    hash('sha256', '{"status":"delivered"}'), NotificationDeliveryEvidenceType::ConfirmedDelivered,
                    'provider-message.foreign-version', $callback->observedAt,
                ), $actor, 'reject changed callback connection version');
                self::fail('A callback for a stale connection version was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider callback binding is unavailable or stale.', $exception->getMessage());
            }
        });
    }

    public function test_attempt_route_binding_is_immutable_after_preparation(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 1, CanonicalIdentifier::generate(), 1,
            'credential.reference', 1, 'sender.reference',
        );

        $this->expectException(QueryException::class);
        DB::transaction(function () use ($ledger, $delivery, $actor, $route): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'immutable-route-binding-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize immutable route binding');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim immutable route binding');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor,
                'prepare immutable route binding', $route);
            DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)
                ->update(['credential_reference' => 'credential.replaced']);
        });
    }

    public function test_provider_email_evidence_binds_to_exact_attempt_and_replays_idempotently(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $observedAt = CarbonImmutable::now();

        DB::transaction(function () use ($ledger, $delivery, $actor, $observedAt): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'provider-email-evidence-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize provider evidence delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim provider evidence delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor,
                'prepare provider evidence attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin provider evidence attempt');
            $result = new ProviderEmailEvidenceResult(
                'notification-attempt.'.$attempt->value,
                ProviderEmailEvidenceState::ConfirmedDelivered,
                'provider-delivery-reference',
            );

            self::assertSame($attempt->value, $ledger->recordProviderEmailEvidence(
                $result, $observedAt, $actor, 'record provider email evidence')->value);
            $ledger->recordProviderEmailEvidence($result, $observedAt, $actor,
                'replay provider email evidence');

            self::assertSame(1, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->count());
            self::assertSame(NotificationDeliveryEvidenceType::ConfirmedDelivered->value,
                DB::table('communication_notification_delivery_evidence')->where('attempt_id', $attempt->value)
                    ->value('evidence_type'));
            self::assertSame('provider-delivery-reference',
                DB::table('communication_notification_delivery_evidence')->where('attempt_id', $attempt->value)
                    ->value('provider_reference'));
        });
    }

    public function test_provider_email_submission_advances_to_evidence_without_claiming_delivery(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $observedAt = CarbonImmutable::now();

        DB::transaction(function () use ($ledger, $delivery, $actor, $observedAt): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'provider-submission-accepted-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize provider submission delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim provider submission delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare provider submission attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin provider submission attempt');
            $result = new ProviderEmailSubmissionResult(
                ProviderEmailSubmissionState::AcceptedWithoutDeliveryConfirmation, 202,
            );

            self::assertSame($attempt->value, $ledger->recordProviderEmailSubmission(
                'notification-attempt.'.$attempt->value, $result, $observedAt, $actor,
                'record provider submission',
            )->value);
            $ledger->recordProviderEmailSubmission(
                'notification-attempt.'.$attempt->value, $result, $observedAt, $actor,
                'replay provider submission',
            );

            self::assertSame(NotificationDeliveryAttemptState::AwaitingEvidence->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
            self::assertSame(NotificationDeliveryAttemptOutcome::AcceptedWithoutConfirmation->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('outcome'));
            self::assertSame(NotificationDeliveryState::AwaitingEvidence->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            self::assertSame(1, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->count());
            self::assertSame(NotificationDeliveryEvidenceType::DispatchSubmitted->value,
                DB::table('communication_notification_delivery_evidence')->where('attempt_id', $attempt->value)
                    ->value('evidence_type'));
        });
    }

    public function test_provider_email_rejection_closes_the_attempt_without_provider_reference(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $observedAt = CarbonImmutable::now();

        DB::transaction(function () use ($ledger, $delivery, $actor, $observedAt): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'provider-submission-rejected-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize rejected submission delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim rejected submission delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare rejected submission attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin rejected submission attempt');
            $result = new ProviderEmailSubmissionResult(ProviderEmailSubmissionState::Rejected, 422);

            $ledger->recordProviderEmailSubmission(
                'notification-attempt.'.$attempt->value, $result, $observedAt, $actor,
                'record rejected provider submission',
            );
            $ledger->recordProviderEmailSubmission(
                'notification-attempt.'.$attempt->value, $result, $observedAt, $actor,
                'replay rejected provider submission',
            );

            self::assertSame(NotificationDeliveryAttemptState::Closed->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
            self::assertSame(NotificationDeliveryAttemptOutcome::ConfirmedRejected->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('outcome'));
            self::assertSame(NotificationDeliveryState::Failed->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            self::assertSame(NotificationDeliveryEvidenceType::SubmissionRejected->value,
                DB::table('communication_notification_delivery_evidence')->where('attempt_id', $attempt->value)
                    ->value('evidence_type'));
            self::assertNull(DB::table('communication_notification_delivery_evidence')->where('attempt_id', $attempt->value)
                ->value('provider_reference'));
        });
    }

    public function test_provider_submission_replay_rejects_a_changed_transport_status(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $observedAt = CarbonImmutable::now();

        DB::transaction(function () use ($ledger, $delivery, $actor, $observedAt): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'provider-submission-status-replay-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize submission status replay delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim submission status replay delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare submission status replay attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin submission status replay attempt');
            $attemptReference = 'notification-attempt.'.$attempt->value;
            $ledger->recordProviderEmailSubmission($attemptReference,
                new ProviderEmailSubmissionResult(ProviderEmailSubmissionState::Rejected, 422),
                $observedAt, $actor, 'record original submission rejection');

            try {
                $ledger->recordProviderEmailSubmission($attemptReference,
                    new ProviderEmailSubmissionResult(ProviderEmailSubmissionState::Rejected, 550),
                    $observedAt, $actor, 'reject changed submission status replay');
                self::fail('A changed provider transport status was accepted as the same submission replay.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider submission result conflicts with the Attempt.',
                    $exception->getMessage());
            }

            self::assertSame(1, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->count());
        });
    }

    public function test_conflicting_terminal_evidence_does_not_select_a_winner(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);
        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'conflict-delivery-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize conflict delivery');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim conflict delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare conflict attempt');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin conflict attempt');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence,
                $actor, 'await conflict evidence');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence,
                null, $actor, 'await conflict attempt evidence');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'conflict-delivered', 'provider-message-3', CarbonImmutable::now(), $actor,
                'record delivered conflict evidence');
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ConfirmedNonDelivery,
                'conflict-non-delivery', 'provider-message-3', CarbonImmutable::now(), $actor,
                'record non-delivery conflict evidence');
            $ledger->reconcileAttemptEvidence($attempt, 3, 3, $actor,
                'reconcile conflicting evidence');
        });
    }

    public function test_expired_claim_releases_only_a_prepared_attempt(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ledger, $delivery, $worker): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-claim-key', CarbonImmutable::now()->addHour(), $worker,
                'materialize expired claim');
            $ledger->claimPending($delivery, $worker, CarbonImmutable::now()->addMinute(),
                'claim expired delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $worker, 'prepare expired attempt');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['claimed_until' => CarbonImmutable::now()->subMinute()]);
            self::assertSame(3, $ledger->releaseExpiredClaim($delivery, 2, $worker,
                'release expired prepared claim'));
            self::assertSame(NotificationDeliveryState::Pending->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            self::assertSame(NotificationDeliveryAttemptState::Cancelled->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
        });
    }

    public function test_authenticated_callback_after_expired_pre_dispatch_claim_is_rejected(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::generate();
        $connection = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 1, $connection, 5,
            'credential.expired-claim', 2, 'sender.expired-claim',
        );

        DB::transaction(function () use ($ledger, $delivery, $worker, $connection, $route): void {
            $ledger->materializePending($delivery, null, null, 'recipient-expired-claim', 'account.security',
                'email', 'expired-pre-dispatch-callback-key', CarbonImmutable::now()->addHour(), $worker,
                'materialize expired pre-dispatch callback delivery');
            $ledger->claimPending($delivery, $worker, CarbonImmutable::now()->addMinute(),
                'claim expired pre-dispatch callback delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $worker,
                'prepare expired pre-dispatch callback attempt', $route);
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['claimed_until' => CarbonImmutable::now()->subMinute()]);
            $ledger->releaseExpiredClaim($delivery, 2, $worker,
                'cancel expired pre-dispatch callback attempt');
            $callback = new AuthenticatedProviderCallbackEvidence(
                $connection->value, 5, 'provider-event.after-cancel', 'notification-attempt.'.$attempt->value,
                hash('sha256', '{"status":"delivered"}'), NotificationDeliveryEvidenceType::ConfirmedDelivered,
                'provider-message.after-cancel', CarbonImmutable::now()->subSeconds(2),
            );

            try {
                $ledger->recordAuthenticatedProviderCallback($callback, $worker,
                    'reject callback for cancelled pre-dispatch attempt');
                self::fail('A provider callback for a cancelled pre-dispatch attempt was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider callback binding is unavailable or stale.',
                    $exception->getMessage());
            }
            self::assertSame(NotificationDeliveryAttemptState::Cancelled->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
            self::assertSame(0, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->count());
        });
    }

    public function test_expired_claim_with_dispatching_attempt_remains_blocked(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);
        DB::transaction(function () use ($ledger, $delivery, $worker): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'uncertain-expired-claim-key', CarbonImmutable::now()->addHour(), $worker,
                'materialize uncertain claim');
            $ledger->claimPending($delivery, $worker, CarbonImmutable::now()->subMinute(),
                'claim uncertain delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $worker, 'prepare uncertain attempt');
            $ledger->beginAttempt($attempt, 1, $worker, 'begin uncertain attempt');
            $ledger->releaseExpiredClaim($delivery, 2, $worker, 'release uncertain claim');
        });
    }

    public function test_expired_claim_cannot_be_released_by_a_different_worker(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $claimingWorker = CanonicalIdentifier::generate();
        $differentWorker = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $delivery, $claimingWorker, $differentWorker): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'wrong-worker-expired-claim-key', CarbonImmutable::now()->addHour(), $claimingWorker,
                'materialize wrong-worker expired claim');
            $ledger->claimPending($delivery, $claimingWorker, CarbonImmutable::now()->subMinute(),
                'claim wrong-worker expired delivery');
            $ledger->releaseExpiredClaim($delivery, 2, $differentWorker,
                'reject wrong-worker expired claim release');
        });
    }

    public function test_expired_claim_does_not_requeue_a_delivery_past_its_validity_boundary(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $worker): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'expired-claim-validity-key', CarbonImmutable::now()->addHour(), $worker,
                'materialize expired claim validity delivery');
            $ledger->claimPending($delivery, $worker, CarbonImmutable::now()->addMinute(),
                'claim expired validity delivery');
            $attempt = $ledger->prepareAttempt($delivery, 2, $worker, 'prepare expired validity attempt');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['valid_until' => CarbonImmutable::now()->subMinute(),
                    'claimed_until' => CarbonImmutable::now()->subMinute()]);

            self::assertSame(3, $ledger->releaseExpiredClaim($delivery, 2, $worker,
                'expire delivery after claim lease recovery'));
            self::assertSame(NotificationDeliveryState::Expired->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            self::assertSame(NotificationDeliveryAttemptState::Cancelled->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
        });
    }

    public function test_expiry_and_transition_reject_stale_delivery_revisions(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'stale-revision-boundary-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize stale revision boundary');

            try {
                $ledger->expirePendingIfDue($delivery, 2, CarbonImmutable::now()->addHour(), $actor,
                    'reject stale expiry revision');
                self::fail('A stale expiry revision was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification delivery is unavailable or stale.', $exception->getMessage());
            }

            try {
                $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::Processing, $actor,
                    'reject generic processing transition');
                self::fail('A generic processing transition was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification delivery processing requires its guarded claim path.', $exception->getMessage());
            }
        });
    }

    public function test_provider_dispatch_snapshot_rejects_missing_and_stale_bindings(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $actor): void {
            try {
                $ledger->providerDispatchSnapshot(CanonicalIdentifier::generate(), 1, 1, $actor);
                self::fail('A missing provider dispatch Attempt was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider dispatch Attempt is unavailable.', $exception->getMessage());
            }

            $delivery = CanonicalIdentifier::generate();
            $route = new ProviderRouteSelectionCandidate(
                CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
                CanonicalIdentifier::generate(), 1, 1, CanonicalIdentifier::generate(), 1,
                'credential.reference', 1, 'sender.reference',
            );
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'dispatch-binding-boundary-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize dispatch binding boundary');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim dispatch binding boundary');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare dispatch binding boundary', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin dispatch binding boundary');

            try {
                $ledger->providerDispatchSnapshot($attempt, 1, 2, $actor);
                self::fail('A stale provider dispatch binding was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider dispatch binding is unavailable or stale.', $exception->getMessage());
            }
        });
    }

    public function test_provider_evidence_snapshot_rejects_missing_and_non_evidence_bindings(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $route = new ProviderRouteSelectionCandidate(
            CanonicalIdentifier::generate(), ProviderChannel::Email, 'account.security', 'main',
            CanonicalIdentifier::generate(), 1, 1, CanonicalIdentifier::generate(), 1,
            'credential.reference', 1, 'sender.reference',
        );

        DB::transaction(function () use ($ledger, $delivery, $actor, $route): void {
            try {
                $ledger->providerEvidenceSnapshot(CanonicalIdentifier::generate());
                self::fail('A missing provider evidence Attempt was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider evidence Attempt is unavailable.', $exception->getMessage());
            }

            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'evidence-binding-boundary-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize evidence binding boundary');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim evidence binding boundary');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare evidence binding boundary', $route);
            $ledger->beginAttempt($attempt, 1, $actor, 'begin evidence binding boundary');

            try {
                $ledger->providerEvidenceSnapshot($attempt);
                self::fail('A dispatching provider evidence binding was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider evidence Attempt is unavailable or stale.', $exception->getMessage());
            }

            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence, $actor,
                'await evidence binding boundary');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence, null,
                $actor, 'await evidence attempt binding boundary');
            self::assertSame('notification-attempt.'.$attempt->value,
                $ledger->providerEvidenceSnapshot($attempt)['attempt_reference']);
        });
    }

    public function test_provider_email_submission_unknown_outcome_remains_awaiting_evidence(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'unknown-submission-boundary-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize unknown submission boundary');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim unknown submission boundary');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare unknown submission boundary');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin unknown submission boundary');
            $reference = 'notification-attempt.'.$attempt->value;
            $result = new ProviderEmailSubmissionResult(ProviderEmailSubmissionState::OutcomeUnknown, 503);

            self::assertSame($attempt->value, $ledger->recordProviderEmailSubmission(
                $reference, $result, CarbonImmutable::now(), $actor, 'record unknown submission boundary',
            )->value);
            self::assertSame(NotificationDeliveryAttemptState::AwaitingEvidence->value,
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('state'));
            self::assertNull(
                DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->value('outcome'));
            self::assertSame(NotificationDeliveryState::AwaitingEvidence->value,
                DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('state'));
            self::assertSame(NotificationDeliveryEvidenceType::OutcomeUnknown->value,
                DB::table('communication_notification_delivery_evidence')->where('attempt_id', $attempt->value)
                    ->value('evidence_type'));
        });
    }

    public function test_provider_email_evidence_unknown_and_conflicting_states_are_recorded(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'unknown-evidence-boundary-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize unknown evidence boundary');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim unknown evidence boundary');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare unknown evidence boundary');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin unknown evidence boundary');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence, $actor,
                'await unknown evidence boundary');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence, null,
                $actor, 'await unknown evidence attempt boundary');
            $reference = 'notification-attempt.'.$attempt->value;

            $ledger->recordProviderEmailEvidence(
                new ProviderEmailEvidenceResult($reference, ProviderEmailEvidenceState::OutcomeUnknown),
                CarbonImmutable::now(), $actor, 'record unknown evidence boundary',
            );
            $ledger->recordProviderEmailEvidence(
                new ProviderEmailEvidenceResult($reference, ProviderEmailEvidenceState::ConflictingEvidence),
                CarbonImmutable::now()->addSecond(), $actor, 'record conflicting evidence boundary',
            );

            self::assertSame(2, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->count());
            self::assertSame(1, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->where('evidence_type', NotificationDeliveryEvidenceType::OutcomeUnknown->value)->count());
            self::assertSame(1, DB::table('communication_notification_delivery_evidence')
                ->where('attempt_id', $attempt->value)->where('evidence_type', NotificationDeliveryEvidenceType::Conflicting->value)->count());
        });
    }

    public function test_provider_result_entry_points_reject_invalid_attempt_references(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $actor): void {
            try {
                $ledger->recordProviderEmailEvidence(
                    new ProviderEmailEvidenceResult('missing-attempt-reference', ProviderEmailEvidenceState::OutcomeUnknown),
                    CarbonImmutable::now(), $actor, 'reject missing evidence attempt',
                );
                self::fail('A provider evidence result without a persisted Attempt was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider evidence attempt is unavailable.', $exception->getMessage());
            }

            try {
                $ledger->recordProviderEmailSubmission(
                    'invalid attempt reference',
                    new ProviderEmailSubmissionResult(ProviderEmailSubmissionState::OutcomeUnknown),
                    CarbonImmutable::now(), $actor, 'reject invalid submission reference',
                );
                self::fail('An invalid provider submission reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider submission attempt is unavailable.', $exception->getMessage());
            }

            try {
                $ledger->recordProviderEmailSubmission(
                    'missing-attempt-reference',
                    new ProviderEmailSubmissionResult(ProviderEmailSubmissionState::OutcomeUnknown),
                    CarbonImmutable::now(), $actor, 'reject missing submission attempt',
                );
                self::fail('A provider submission result without a persisted Attempt was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider submission attempt is unavailable.', $exception->getMessage());
            }
        });
    }

    public function test_evidence_replay_with_changed_observation_is_rejected(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'evidence-replay-boundary-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize evidence replay boundary');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim evidence replay boundary');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare evidence replay boundary');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin evidence replay boundary');
            $observedAt = CarbonImmutable::now();
            $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderAccepted,
                'evidence-replay-reference', 'evidence-replay-provider', $observedAt, $actor,
                'record evidence replay boundary');

            try {
                $ledger->recordEvidence($attempt, NotificationDeliveryEvidenceType::ProviderAccepted,
                    'evidence-replay-reference', 'evidence-replay-provider', $observedAt->addMinute(), $actor,
                    'reject changed evidence replay');
                self::fail('A changed notification evidence replay was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification delivery evidence replay conflicts.', $exception->getMessage());
            }
        });
    }

    public function test_not_dispatched_outcome_cannot_close_an_attempt_after_dispatch_started(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'not-dispatched-after-start-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize not dispatched after start');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim not dispatched after start');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare not dispatched after start');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin not dispatched after start');

            try {
                $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::Closed,
                    NotificationDeliveryAttemptOutcome::NotDispatched, $actor,
                    'reject not dispatched after start');
                self::fail('A dispatching Attempt was closed as not dispatched.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Not-dispatched outcome requires a prepared attempt.', $exception->getMessage());
            }
        });
    }

    public function test_reconciliation_requires_terminal_evidence_and_exact_revisions(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $delivery, $actor): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'reconciliation-boundary-key', CarbonImmutable::now()->addHour(), $actor,
                'materialize reconciliation boundary');
            $ledger->claimPending($delivery, $actor, CarbonImmutable::now()->addMinute(),
                'claim reconciliation boundary');
            $attempt = $ledger->prepareAttempt($delivery, 2, $actor, 'prepare reconciliation boundary');
            $ledger->beginAttempt($attempt, 1, $actor, 'begin reconciliation boundary');
            $ledger->transitionDelivery($delivery, 2, NotificationDeliveryState::AwaitingEvidence, $actor,
                'await reconciliation boundary');
            $ledger->transitionAttempt($attempt, 2, NotificationDeliveryAttemptState::AwaitingEvidence, null,
                $actor, 'await reconciliation attempt boundary');

            try {
                $ledger->reconcileAttemptEvidence($attempt, 3, 3, $actor,
                    'reject reconciliation without terminal evidence');
                self::fail('Reconciliation accepted without terminal evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification delivery evidence does not establish a terminal outcome.', $exception->getMessage());
            }

            try {
                $ledger->reconcileAttemptEvidence($attempt, 3, 2, $actor,
                    'reject stale reconciliation delivery revision');
                self::fail('Reconciliation accepted a stale delivery revision.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification delivery is unavailable or stale for reconciliation.', $exception->getMessage());
            }
        });
    }

    public function test_attempt_endpoint_binding_is_recipient_scoped_and_immutable(): void
    {
        $ledger = new NotificationDeliveryLedger;
        $delivery = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::generate();
        $endpointReference = 'email-endpoint.'.str_repeat('a', 64);
        $otherEndpointReference = 'email-endpoint.'.str_repeat('b', 64);

        DB::transaction(function () use ($ledger, $delivery, $worker, $endpointReference, $otherEndpointReference): void {
            $ledger->materializePending($delivery, null, null, 'recipient-reference', 'account.security',
                'email', 'attempt-endpoint-binding-key', CarbonImmutable::now()->addHour(), $worker,
                'materialize endpoint binding delivery');
            $deliveryRevision = $ledger->claimPending($delivery, $worker, CarbonImmutable::now()->addMinute(),
                'claim endpoint binding delivery');
            $attempt = $ledger->prepareAttempt($delivery, $deliveryRevision, $worker, 'prepare endpoint binding attempt');
            $attemptRevision = $ledger->beginAttempt($attempt, 1, $worker, 'begin endpoint binding attempt');

            try {
                $ledger->bindRecipientEndpoint($attempt, $attemptRevision, $deliveryRevision, $worker,
                    'other-recipient', $endpointReference, $worker, 'reject foreign endpoint binding');
                self::fail('An endpoint for another recipient was bound to the Attempt.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider endpoint binding is unavailable or stale.', $exception->getMessage());
            }

            $ledger->bindRecipientEndpoint($attempt, $attemptRevision, $deliveryRevision, $worker,
                'recipient-reference', $endpointReference, $worker, 'bind exact recipient endpoint');
            try {
                $ledger->bindRecipientEndpoint($attempt, $attemptRevision, $deliveryRevision, $worker,
                    'recipient-reference', $otherEndpointReference, $worker, 'reject endpoint substitution');
                self::fail('A different endpoint was substituted for the Attempt.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification provider endpoint binding conflicts.', $exception->getMessage());
            }

            self::assertSame($endpointReference,
                DB::table('communication_notification_attempt_endpoint_bindings')
                    ->where('attempt_id', $attempt->value)->value('endpoint_reference'));
        });
    }

    private function channelBinding(): NotificationPolicyChannelBinding
    {
        $actor = CanonicalIdentifier::generate();
        $probe = new class implements ChannelQualificationProbe
        {
            public function inspect(ChannelQualificationRequest $request): ChannelQualificationObservation
            {
                $checkedAt = CarbonImmutable::now()->subMinutes(5);

                return new ChannelQualificationObservation('delivery-test-probe', ChannelQualificationResult::Qualified,
                    $checkedAt, $checkedAt->addHour(), 'fixture:delivery-channel:'.$request->selectionGeneration);
            }
        };
        $adapters = new ProviderAdapterRegistry;
        $adapters->register(new ProviderAdapterDefinition('delivery-test.email', 1, [
            ProviderChannel::Email->value => [ProviderAdapterCapability::Dispatch,
                ProviderAdapterCapability::DeliveryEvidence, ProviderAdapterCapability::NonDeliveryEvidence],
        ], $probe));
        $store = new ChannelCatalogueStore($this, $adapters);
        $catalogue = $store->register(ProviderChannel::Email, ['label' => 'Synthetic delivery test email'],
            $actor, 'register delivery test channel');
        $contract = $store->createVersion($catalogue, [
            'adapter_identity' => 'delivery-test.email', 'adapter_version' => 1,
            'capabilities' => ['dispatch', 'delivery_evidence', 'non_delivery_evidence'],
            'destination' => 'registered-recipient', 'content' => 'registered-template',
        ], $actor, 'create delivery test contract');
        $store->validateVersion($contract, $actor, 'validate delivery test contract');
        $store->publishVersion($contract, 1, $actor, 'publish delivery test contract');
        $qualification = $store->qualifyVersion($catalogue, 1, $contract, 2, 0, 'test', 'structural_test',
            $actor, 'record delivery test qualification observation');
        $applicability = CanonicalIdentifier::generate();
        $impact = CanonicalIdentifier::generate();
        $store->selectEffectiveVersion($catalogue, 1, 0, $contract, 2, $qualification,
            $applicability, $impact, 'test', 'structural_test', $actor, 'select delivery test contract');
        $store->activate($catalogue, 1, $qualification, $applicability, 'test', 'structural_test',
            $actor, 'activate delivery test channel');

        return DB::transaction(fn () => (new DatabaseNotificationPolicyChannelBindingResolver)->current($catalogue));
    }
}
