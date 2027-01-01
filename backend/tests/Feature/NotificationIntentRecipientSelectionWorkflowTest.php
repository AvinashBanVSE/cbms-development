<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\ChannelCatalogueStore;
use App\Application\Communication\ChannelQualificationObservation;
use App\Application\Communication\ChannelQualificationProbe;
use App\Application\Communication\ChannelQualificationRequest;
use App\Application\Communication\ChannelQualificationResult;
use App\Application\Communication\DatabaseNotificationPolicyChannelBindingResolver;
use App\Application\Communication\NotificationDeliveryLedger;
use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationEventOccurrence;
use App\Application\Communication\NotificationEventOccurrenceReader;
use App\Application\Communication\NotificationDueIntentPlanningWorker;
use App\Application\Communication\NotificationIntentDeliveryPlanExecution;
use App\Application\Communication\NotificationIntentRecipientSelectionWorkflow;
use App\Application\Communication\NotificationIntentState;
use App\Application\Communication\NotificationPolicyChannelBinding;
use App\Application\Communication\NotificationPolicyChannelBindingResolver;
use App\Application\Communication\NotificationPolicyApplicabilityResolver;
use App\Application\Communication\NotificationPolicyConfiguration;
use App\Application\Communication\NotificationPolicyEffectiveVersionReader;
use App\Application\Communication\NotificationPolicyRuntimeSelection;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionService;
use App\Application\Communication\NotificationRecipientSelector;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Application\Communication\NotificationScheduleOccurrenceState;
use App\Application\Communication\NotificationTimingLedger;
use App\Application\Communication\NotificationWorkerClaimCoordinator;
use App\Application\Communication\ProviderAdapterCapability;
use App\Application\Communication\ProviderAdapterDefinition;
use App\Application\Communication\ProviderAdapterRegistry;
use App\Application\Communication\ProviderChannel;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class NotificationIntentRecipientSelectionWorkflowTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_delivery_plan_rejects_control_characters_in_reason_before_selection_or_persistence(): void
    {
        $occurrence = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::generate();
        $selection = new NotificationIntentRecipientSelectionWorkflow(
            $this->selectionService($occurrence, $version, null), $this->channelBindingResolver(),
        );
        $execution = new NotificationIntentDeliveryPlanExecution(
            $selection, new NotificationDeliveryLedger, new NotificationTimingLedger,
        );

        DB::transaction(function () use ($execution, $intent, $worker): void {
            foreach (["line\nbreak", "line\rbreak", "nul\0byte"] as $reason) {
                try {
                    $execution->execute($intent, $worker, $reason);
                    self::fail('A control character was accepted in a delivery-plan reason.');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame('Notification intent delivery planning reason is invalid.', $exception->getMessage());
                }
            }

            self::assertFalse(DB::table('communication_notification_deliveries')
                ->where('source_intent_id', $intent->value)->exists());
        });
    }

    public function test_claimed_intent_resolves_recipients_from_its_exact_effective_policy_version(): void
    {
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $recipient = CanonicalIdentifier::generate();
        $timing = new NotificationTimingLedger;
        DB::transaction(function () use ($worker, $occurrence, $intent, $version, $recipient, $timing): void {
            $timing->materializeOccurrence($occurrence, $version, 'selection-occurrence',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $worker,
                'materialize recipient-selection occurrence');
            $timing->claimOccurrence($occurrence, $worker, CarbonImmutable::now()->addMinute(), 'claim occurrence');
            $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'selection-intent',
                $worker, 'materialize recipient-selection intent');
            $timing->claimIntent($intent, $worker, CarbonImmutable::now()->addMinute(), 'claim intent');

            $workflow = new NotificationIntentRecipientSelectionWorkflow(
                $this->selectionService($occurrence, $version, $recipient),
                $this->channelBindingResolver(),
            );
            $resolved = $workflow->resolve($intent, $worker);

            self::assertSame($intent->value, $resolved->intent->value);
            self::assertSame($occurrence->value, $resolved->occurrence->value);
            self::assertSame($version->value, $resolved->policyVersion->value);
            self::assertSame('notification.worker', $resolved->consumerReference);
            self::assertSame('account.security', $resolved->purpose);
            self::assertSame('email', $resolved->channel->channel);
            self::assertSame(1, $resolved->channel->generation);
            self::assertSame([$recipient->value], array_map(
                static fn (NotificationRecipientCandidate $candidate): string => $candidate->reference,
                $resolved->recipients->recipients,
            ));
            self::assertSame(NotificationIntentState::Processing->value,
                DB::table('communication_notification_intents')->where('id', $intent->value)->value('state'));
        });
    }

    public function test_digest_policy_cannot_fall_through_to_individual_delivery_planning(): void
    {
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $recipient = CanonicalIdentifier::generate();
        $timing = new NotificationTimingLedger;
        $timing->materializeOccurrence($occurrence, $version, 'digest-policy-occurrence',
            CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $worker,
            'materialize digest-policy occurrence');
        $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'digest-policy-intent',
            $worker, 'materialize digest-policy intent');
        $timing->claimOccurrence($occurrence, $worker, CarbonImmutable::now()->addMinute(), 'claim digest occurrence');
        $timing->claimIntent($intent, $worker, CarbonImmutable::now()->addMinute(), 'claim digest intent');
        $selection = new NotificationIntentRecipientSelectionWorkflow(
            $this->selectionService($occurrence, $version, $recipient, timing: 'digest'),
            $this->channelBindingResolver(),
        );
        $execution = new NotificationIntentDeliveryPlanExecution($selection, new NotificationDeliveryLedger, $timing);

        try {
            DB::transaction(fn () => $execution->execute($intent, $worker, 'reject individual digest delivery'));
            self::fail('A digest policy was materialized as an ordinary individual delivery.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Digest notification requires collection execution.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('communication_notification_deliveries')->where('source_intent_id', $intent->value)->count());
        self::assertSame(NotificationIntentState::Processing->value,
            DB::table('communication_notification_intents')->where('id', $intent->value)->value('state'));
        self::assertSame(NotificationScheduleOccurrenceState::Processing->value,
            DB::table('communication_notification_schedule_occurrences')->where('id', $occurrence->value)->value('state'));
    }

    public function test_due_worker_claims_recipient_work_and_materializes_deliveries_atomically(): void
    {
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $recipient = CanonicalIdentifier::generate();
        $timing = new NotificationTimingLedger;
        $deliveries = new NotificationDeliveryLedger;
        $timing->materializeOccurrence($occurrence, $version, 'due-worker-occurrence',
            CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $worker,
            'materialize due worker occurrence');
        $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'due-worker-intent',
            $worker, 'materialize due worker intent');
        $selection = new NotificationIntentRecipientSelectionWorkflow(
            $this->selectionService($occurrence, $version, $recipient), $this->channelBindingResolver(),
        );
        $plans = new NotificationIntentDeliveryPlanExecution($selection, $deliveries, $timing);
        $runner = new NotificationDueIntentPlanningWorker(
            new NotificationWorkerClaimCoordinator($timing, $deliveries), $plans,
        );

        $planned = $runner->planDue($worker, CarbonImmutable::now()->addMinute(), 'plan due notification intent');

        self::assertCount(1, $planned);
        self::assertSame($occurrence->value, $planned[0]['occurrence']->value);
        self::assertSame($intent->value, $planned[0]['intent']->value);
        self::assertCount(1, $planned[0]['deliveries']);
        self::assertSame(NotificationIntentState::Completed->value,
            DB::table('communication_notification_intents')->where('id', $intent->value)->value('state'));
        self::assertSame(NotificationScheduleOccurrenceState::Completed->value,
            DB::table('communication_notification_schedule_occurrences')->where('id', $occurrence->value)->value('state'));
        self::assertSame($intent->value, DB::table('communication_notification_deliveries')
            ->where('id', $planned[0]['deliveries'][0]->value)->value('source_intent_id'));

        self::assertSame([], $runner->planDue($worker, CarbonImmutable::now()->addMinute(),
            'replay completed notification intent plan'));
        self::assertSame(1, DB::table('communication_notification_deliveries')
            ->where('source_intent_id', $intent->value)->count());
    }

    public function test_unclaimed_intent_cannot_resolve_recipients(): void
    {
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $timing = new NotificationTimingLedger;
        DB::transaction(function () use ($worker, $occurrence, $intent, $version, $timing): void {
            $timing->materializeOccurrence($occurrence, $version, 'unclaimed-occurrence',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $worker,
                'materialize unclaimed occurrence');
            $timing->claimOccurrence($occurrence, $worker, CarbonImmutable::now()->addMinute(), 'claim occurrence');
            $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'unclaimed-intent',
                $worker, 'materialize unclaimed intent');
            $workflow = new NotificationIntentRecipientSelectionWorkflow(
                $this->selectionService($occurrence, $version, CanonicalIdentifier::generate()),
                $this->channelBindingResolver(),
            );

            $this->expectExceptionMessage('Claimed notification intent is unavailable.');
            $workflow->resolve($intent, $worker);
        });
    }

    public function test_claimed_intent_materializes_all_selected_recipients_with_evidence_then_completes(): void
    {
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $recipient = CanonicalIdentifier::generate();
        $secondRecipient = CanonicalIdentifier::generate();
        $catalogue = $this->qualifiedEmailCatalogue();
        $timing = new NotificationTimingLedger;
        DB::transaction(function () use ($worker, $occurrence, $intent, $version, $recipient, $secondRecipient, $catalogue, $timing): void {
            $timing->materializeOccurrence($occurrence, $version, 'delivery-plan-occurrence',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $worker,
                'materialize delivery-plan occurrence');
            $timing->claimOccurrence($occurrence, $worker, CarbonImmutable::now()->addMinute(), 'claim occurrence');
            $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'delivery-plan-intent',
                $worker, 'materialize delivery-plan intent');
            $timing->claimIntent($intent, $worker, CarbonImmutable::now()->addMinute(), 'claim intent');

            $selection = new NotificationIntentRecipientSelectionWorkflow(
                $this->selectionService($occurrence, $version, [$recipient, $secondRecipient], $catalogue),
                new DatabaseNotificationPolicyChannelBindingResolver,
            );
            $execution = new NotificationIntentDeliveryPlanExecution($selection,
                new NotificationDeliveryLedger, $timing);
            $deliveryIds = $execution->execute($intent, $worker, 'materialize complete recipient plan');

            self::assertCount(2, $deliveryIds);
            $deliveries = DB::table('communication_notification_deliveries')->whereIn('id',
                array_map(static fn (CanonicalIdentifier $id): string => $id->value, $deliveryIds))
                ->orderBy('recipient_reference')->get();
            $expectedRecipients = [$recipient->value, $secondRecipient->value];
            sort($expectedRecipients, SORT_STRING);
            self::assertSame($expectedRecipients, $deliveries->pluck('recipient_reference')->all());
            foreach ($deliveries as $delivery) {
                self::assertSame('synthetic-eligibility-evidence', $delivery->recipient_eligibility_evidence_reference);
                self::assertSame('notification.worker', $delivery->recipient_consumer_reference);
                self::assertSame($catalogue->value, $delivery->channel_catalogue_id);
            }
            $firstDeliveryId = DatabaseRow::string($deliveries->first(), 'id');
            $history = DB::table('communication_notification_delivery_history')
                ->where('delivery_id', $firstDeliveryId)->where('revision', 1)->first();
            self::assertSame('synthetic-eligibility-evidence',
                json_decode($history->snapshot, true, flags: JSON_THROW_ON_ERROR)['recipient_eligibility_evidence_reference']);
            self::assertSame('notification.worker',
                json_decode($history->snapshot, true, flags: JSON_THROW_ON_ERROR)['recipient_consumer_reference']);
            self::assertSame('completed', DB::table('communication_notification_intents')->where('id', $intent->value)->value('state'));
            self::assertSame('completed', DB::table('communication_notification_schedule_occurrences')
                ->where('id', $occurrence->value)->value('state'));
        });
    }

    public function test_claimed_intent_with_no_eligible_recipients_is_suppressed_without_delivery(): void
    {
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $catalogue = $this->qualifiedEmailCatalogue();
        $timing = new NotificationTimingLedger;
        DB::transaction(function () use ($worker, $occurrence, $intent, $version, $catalogue, $timing): void {
            $timing->materializeOccurrence($occurrence, $version, 'empty-plan-occurrence',
                CarbonImmutable::now()->subMinute(), CarbonImmutable::now()->addHour(), $worker,
                'materialize empty-plan occurrence');
            $timing->claimOccurrence($occurrence, $worker, CarbonImmutable::now()->addMinute(), 'claim occurrence');
            $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'empty-plan-intent',
                $worker, 'materialize empty-plan intent');
            $timing->claimIntent($intent, $worker, CarbonImmutable::now()->addMinute(), 'claim intent');
            $selection = new NotificationIntentRecipientSelectionWorkflow(
                $this->selectionService($occurrence, $version, null, $catalogue),
                new DatabaseNotificationPolicyChannelBindingResolver,
            );
            $execution = new NotificationIntentDeliveryPlanExecution($selection,
                new NotificationDeliveryLedger, $timing);

            self::assertSame([], $execution->execute($intent, $worker, 'no eligible recipients'));
            self::assertSame('suppressed', DB::table('communication_notification_intents')->where('id', $intent->value)->value('state'));
            self::assertSame('skipped', DB::table('communication_notification_schedule_occurrences')
                ->where('id', $occurrence->value)->value('state'));
            self::assertFalse(DB::table('communication_notification_deliveries')->where('source_intent_id', $intent->value)->exists());
        });
    }

    public function test_claimed_intent_that_expires_during_selection_is_terminally_expired_without_delivery(): void
    {
        $startedAt = CarbonImmutable::now();
        $worker = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $version = CanonicalIdentifier::generate();
        $recipient = CanonicalIdentifier::generate();
        $catalogue = $this->qualifiedEmailCatalogue();
        $timing = new NotificationTimingLedger;

        Carbon::setTestNow($startedAt);
        CarbonImmutable::setTestNow($startedAt);
        try {
            DB::transaction(function () use ($startedAt, $worker, $occurrence, $intent, $version, $recipient, $catalogue, $timing): void {
                $timing->materializeOccurrence($occurrence, $version, 'expiring-plan-occurrence',
                    $startedAt->subMinute(), $startedAt->addSeconds(5), $worker,
                    'materialize expiring delivery-plan occurrence');
                $timing->claimOccurrence($occurrence, $worker, $startedAt->addMinute(), 'claim occurrence');
                $timing->materializeIntent($intent, $occurrence, $version, 'account.security', 'expiring-plan-intent',
                    $worker, 'materialize expiring delivery-plan intent');
                $timing->claimIntent($intent, $worker, $startedAt->addMinute(), 'claim intent');

                Carbon::setTestNow($startedAt->addSeconds(6));
                CarbonImmutable::setTestNow($startedAt->addSeconds(6));
                $selection = new NotificationIntentRecipientSelectionWorkflow(
                    $this->selectionService($occurrence, $version, $recipient, $catalogue),
                    new DatabaseNotificationPolicyChannelBindingResolver,
                );
                $execution = new NotificationIntentDeliveryPlanExecution($selection,
                    new NotificationDeliveryLedger, $timing);

                self::assertSame([], $execution->execute($intent, $worker, 'expire plan before delivery'));
                self::assertSame('expired', DB::table('communication_notification_intents')
                    ->where('id', $intent->value)->value('state'));
                self::assertSame('expired', DB::table('communication_notification_schedule_occurrences')
                    ->where('id', $occurrence->value)->value('state'));
                self::assertFalse(DB::table('communication_notification_deliveries')
                    ->where('source_intent_id', $intent->value)->exists());
            });
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_database_channel_binding_resolver_rejects_missing_catalogue_inside_transaction(): void
    {
        DB::transaction(function (): void {
            try {
                (new \App\Application\Communication\DatabaseNotificationPolicyChannelBindingResolver)
                    ->current(CanonicalIdentifier::generate());
                self::fail('A missing channel catalogue produced an effective binding.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Active notification policy channel catalogue is unavailable.', $exception->getMessage());
            }
        });
    }

    private function channelBindingResolver(): NotificationPolicyChannelBindingResolver
    {
        return new class implements NotificationPolicyChannelBindingResolver
        {
            public function current(CanonicalIdentifier $catalogue): NotificationPolicyChannelBinding
            {
                return new NotificationPolicyChannelBinding(
                    $catalogue, 'email', CanonicalIdentifier::generate(), 3, 1,
                );
            }
        };
    }

    private function selectionService(
        CanonicalIdentifier $occurrenceId,
        CanonicalIdentifier $versionId,
        CanonicalIdentifier|array|null $recipient,
        ?CanonicalIdentifier $catalogue = null,
        string $timing = 'immediate',
    ): NotificationRecipientSelectionService {
        $capability = new NotificationRecipientCapabilityContract(
            'account.security.recipient', 'specific_user', 'main', 'account.security',
            'active-account', 'account-reference', 'event',
        );
        $definitionId = CanonicalIdentifier::generate();
        $definition = new NotificationEventDefinitionContract('accounts', 'accounts.owner', ['main'], [
            'recipient_id' => ['type' => 'text', 'classification' => 'sensitive', 'source' => 'accounts',
                'allowed_purposes' => ['account.security'], 'required' => true],
        ], ['recipient_id'], [$capability->code], [], ['notification.worker'], ['account.security'], 'sensitive', [
            $capability->code => $capability->toArray(),
        ]);
        $payloadRecipient = $recipient instanceof CanonicalIdentifier
            ? $recipient->value
            : (is_array($recipient) && ($recipient[0] ?? null) instanceof CanonicalIdentifier
                ? $recipient[0]->value : CanonicalIdentifier::generate()->value);
        $occurrence = new NotificationEventOccurrence($occurrenceId, $definitionId, 1, 'account.owner.created',
            'accounts', 'accounts.owner', 'account.security', $definition,
            ['type' => 'main', 'reference' => 'portal:01'], ['recipient_id' => $payloadRecipient],
            CarbonImmutable::now(), 'success', null, 'actor:01');
        $occurrences = new class($occurrence) implements NotificationEventOccurrenceReader
        {
            public function __construct(private NotificationEventOccurrence $occurrence) {}

            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                return $this->occurrence;
            }
        };
        $runtime = new NotificationPolicyRuntimeSelection(CanonicalIdentifier::generate(), $versionId,
            new NotificationPolicyConfiguration($definitionId, 1, 'account.security', ['mode' => 'self'],
                'independent', $capability->code, ['mode' => 'unconditional'],
                $catalogue ?? CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $timing),
            $definition, 1, 1, 1);
        $policies = new class($runtime) implements NotificationPolicyEffectiveVersionReader
        {
            public function __construct(private NotificationPolicyRuntimeSelection $runtime) {}

            public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
            {
                return $this->runtime;
            }

            public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
            {
                if ($this->runtime->versionId->value !== $version->value) {
                    throw new InvalidArgumentException('Effective test policy version is unavailable.');
                }

                return $this->runtime;
            }

            public function activeForEvent(CanonicalIdentifier $eventDefinition, int $eventDefinitionRevision,
                string $purpose): array
            {
                return [$this->runtime];
            }
        };
        $selectors = new NotificationRecipientSelectorRegistry;
        $selectors->registerForCapability($capability, new class($recipient) implements NotificationRecipientSelector
        {
            /** @param CanonicalIdentifier|list<CanonicalIdentifier>|null $recipient */
            public function __construct(private CanonicalIdentifier|array|null $recipient) {}

            public function family(): string { return 'specific_user'; }

            public function resolve(\App\Application\Communication\NotificationRecipientSelectionRequest $request): array
            {
                SecurityChangeFence::assertHeld();
                $recipients = $this->recipient instanceof CanonicalIdentifier
                    ? [$this->recipient]
                    : ($this->recipient ?? []);

                return array_map(static fn (CanonicalIdentifier $candidate): NotificationRecipientCandidate =>
                    new NotificationRecipientCandidate($candidate->value, $request->capability->context,
                        $request->context['reference'], 'synthetic-eligibility-evidence'), $recipients);
            }
        });
        $applicability = new class implements NotificationPolicyApplicabilityResolver
        {
            public function isApplicable(NotificationPolicyRuntimeSelection $policy, NotificationEventOccurrence $occurrence): bool
            {
                return true;
            }
        };

        return new NotificationRecipientSelectionService(
            $occurrences, $selectors, 'notification.worker', $policies, $applicability,
        );
    }

    private function qualifiedEmailCatalogue(): CanonicalIdentifier
    {
        $actor = CanonicalIdentifier::generate();
        $probe = new class implements ChannelQualificationProbe
        {
            public function inspect(ChannelQualificationRequest $request): ChannelQualificationObservation
            {
                $checkedAt = CarbonImmutable::now()->subMinutes(5);

                return new ChannelQualificationObservation('recipient-plan-test', ChannelQualificationResult::Qualified,
                    $checkedAt, $checkedAt->addHour(), 'fixture:recipient-plan:'.$request->selectionGeneration);
            }
        };
        $adapters = new ProviderAdapterRegistry;
        $adapters->register(new ProviderAdapterDefinition('recipient-plan.email', 1, [
            ProviderChannel::Email->value => [ProviderAdapterCapability::Dispatch,
                ProviderAdapterCapability::DeliveryEvidence, ProviderAdapterCapability::NonDeliveryEvidence],
        ], $probe));
        $store = new ChannelCatalogueStore($this, $adapters);
        $catalogue = $store->register(ProviderChannel::Email, ['label' => 'Synthetic recipient-plan email'],
            $actor, 'register recipient-plan channel');
        $contract = $store->createVersion($catalogue, [
            'adapter_identity' => 'recipient-plan.email', 'adapter_version' => 1,
            'capabilities' => ['dispatch', 'delivery_evidence', 'non_delivery_evidence'],
            'destination' => 'registered-recipient', 'content' => 'registered-template',
        ], $actor, 'create recipient-plan contract');
        $store->validateVersion($contract, $actor, 'validate recipient-plan contract');
        $store->publishVersion($contract, 1, $actor, 'publish recipient-plan contract');
        $qualification = $store->qualifyVersion($catalogue, 1, $contract, 2, 0, 'test', 'structural_test',
            $actor, 'record recipient-plan qualification observation');
        $applicability = CanonicalIdentifier::generate();
        $impact = CanonicalIdentifier::generate();
        $store->selectEffectiveVersion($catalogue, 1, 0, $contract, 2, $qualification,
            $applicability, $impact, 'test', 'structural_test', $actor, 'select recipient-plan contract');
        $store->activate($catalogue, 1, $qualification, $applicability, 'test', 'structural_test',
            $actor, 'activate recipient-plan channel');

        return $catalogue;
    }
}
