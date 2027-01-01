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
use App\Application\Communication\DatabaseNotificationDigestItemEligibilityGuard;
use App\Application\Communication\FailClosedNotificationDigestItemEligibilityGuard;
use App\Application\Communication\NotificationEventOccurrenceReader;
use App\Application\Communication\NotificationRecipientSelectionConsumerResolver;
use App\Application\Communication\NotificationDigestItemEligibilityRequest;
use App\Application\Communication\NotificationDeliveryLedger;
use App\Application\Communication\NotificationDigestCollectionState;
use App\Application\Communication\NotificationDigestApplicationComposition;
use App\Application\Communication\NotificationDigestExecution;
use App\Application\Communication\NotificationDigestLedger;
use App\Application\Communication\NotificationPolicyChannelBinding;
use App\Application\Communication\ProviderAdapterCapability;
use App\Application\Communication\ProviderAdapterDefinition;
use App\Application\Communication\ProviderAdapterRegistry;
use App\Application\Communication\ProviderChannel;
use App\Application\Communication\NotificationTimingLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class NotificationDigestLedgerTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function test_digest_operation_reasons_reject_control_characters_before_persistence(): void
    {
        $ledger = new NotificationDigestLedger;
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $actor): void {
            foreach (["line\nbreak", "line\rbreak", "nul\0byte"] as $index => $reason) {
                try {
                    $ledger->openCollection(
                        CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
                        CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'recipient-reference',
                        CarbonImmutable::now()->subHour(), CarbonImmutable::now()->addHour(),
                        'digest-control-reason-'.$index, $actor, $reason,
                    );
                    self::fail('A digest operation reason containing a control character was accepted.');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame('Notification digest operation reason is invalid.', $exception->getMessage());
                }
            }

            $reasons = ["line\nbreak", "line\rbreak", "nul\0byte"];
            self::assertSame(0, DB::table('communication_notification_digest_collections')
                ->whereIn('reason', $reasons)->count());
            self::assertSame(0, DB::table('communication_notification_digest_collection_history')
                ->whereIn('reason', $reasons)->count());
        });
    }

    public function test_default_digest_item_guard_fails_closed_without_authoritative_facts(): void
    {
        $this->expectExceptionMessage('Notification digest item eligibility authority is unavailable.');
        (new \App\Application\Communication\FailClosedNotificationDigestItemEligibilityGuard)->admit(
            new \App\Application\Communication\NotificationDigestItemEligibilityRequest(
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'digest-item',
                CanonicalIdentifier::generate(), 'recipient-reference',
                'main', 'portal.fixture', 'account.security', 'test request',
            ),
        );
    }

    public function test_container_resolved_digest_execution_defaults_to_fail_closed_item_eligibility(): void
    {
        $execution = $this->app->make(NotificationDigestExecution::class);
        $guard = (new \ReflectionProperty(NotificationDigestExecution::class, 'itemEligibility'))
            ->getValue($execution);

        self::assertInstanceOf(FailClosedNotificationDigestItemEligibilityGuard::class, $guard);
    }

    public function test_database_digest_admission_requires_the_owning_transaction(): void
    {
        $guard = new DatabaseNotificationDigestItemEligibilityGuard(
            $this,
            new class implements NotificationEventOccurrenceReader
            {
                public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): \App\Application\Communication\NotificationEventOccurrence
                {
                    throw new InvalidArgumentException('Event lookup must not run without a transaction.');
                }
            },
            new class implements NotificationRecipientSelectionConsumerResolver
            {
                public function forConsumer(string $consumerReference): \App\Application\Communication\NotificationRecipientSelectionService
                {
                    throw new InvalidArgumentException('Consumer lookup must not run without a transaction.');
                }
            },
            'notification.worker',
        );

        $this->expectExceptionMessage('Notification digest item admission is unavailable.');
        $guard->admit(new NotificationDigestItemEligibilityRequest(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'digest-item',
            CanonicalIdentifier::generate(), 'recipient-reference', 'main', 'portal.fixture',
            'account.security', 'admit digest item',
        ));
    }

    public function test_database_digest_composition_shares_the_authoritative_guard_for_admission_and_execution(): void
    {
        $occurrences = new class implements NotificationEventOccurrenceReader
        {
            public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): NotificationEventOccurrence
            {
                throw new InvalidArgumentException('The composition test must not resolve event facts.');
            }
        };
        $consumers = new class implements NotificationRecipientSelectionConsumerResolver
        {
            public function forConsumer(string $consumerReference): NotificationRecipientSelectionService
            {
                throw new InvalidArgumentException('The composition test must not resolve recipient facts.');
            }
        };
        $composition = NotificationDigestApplicationComposition::database(
            $this, $occurrences, $consumers, 'notification.worker',
        );
        $ledgerGuard = (new \ReflectionProperty(NotificationDigestLedger::class, 'itemEligibility'))
            ->getValue($composition->ledger);
        $executionGuard = (new \ReflectionProperty(NotificationDigestExecution::class, 'itemEligibility'))
            ->getValue($composition->execution);

        self::assertInstanceOf(DatabaseNotificationDigestItemEligibilityGuard::class, $ledgerGuard);
        self::assertSame($ledgerGuard, $executionGuard);
    }

    public function test_database_composed_execution_rechecks_current_recipient_selection_before_materializing_delivery(): void
    {
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $event = CanonicalIdentifier::generate();
        $definition = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $admission = new AllowNotificationDigestItemEligibilityGuard;
        $ledger = new NotificationDigestLedger($admission);
        $eventContract = new \App\Application\Communication\NotificationEventDefinitionContract(
            'digest.test', 'digest.test', ['main'], [], [], [], [], [], ['account.security'], 'normal',
        );
        $eventFacts = new \App\Application\Communication\NotificationEventOccurrence(
            $event, $definition, 1, 'digest.current-selection', 'digest.test', 'digest.test',
            'account.security', $eventContract, ['reference' => 'portal.fixture'], [],
            CarbonImmutable::now()->subMinute(), 'success', null, $actor->value,
        );
        $consumers = new class implements NotificationRecipientSelectionConsumerResolver
        {
            /** @var list<string> */
            public array $calls = [];

            public function forConsumer(string $consumerReference): \App\Application\Communication\NotificationRecipientSelectionService
            {
                $this->calls[] = $consumerReference;
                throw new InvalidArgumentException('Current recipient selection is unavailable.');
            }
        };
        $composition = NotificationDigestApplicationComposition::database(
            $this,
            new class($eventFacts) implements NotificationEventOccurrenceReader
            {
                public function __construct(private readonly \App\Application\Communication\NotificationEventOccurrence $event) {}

                public function forRegisteredConsumer(CanonicalIdentifier $occurrence, string $consumerReference): \App\Application\Communication\NotificationEventOccurrence
                {
                    \PHPUnit\Framework\Assert::assertSame($this->event->id->value, $occurrence->value);
                    \PHPUnit\Framework\Assert::assertSame('notification.worker', $consumerReference);

                    return $this->event;
                }
            },
            $consumers,
            'notification.worker',
        );
        DB::transaction(function () use (
            $ledger, $composition, $collection, $occurrence, $intent, $policy, $event, $definition,
            $delivery, $actor, $consumers,
        ): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-current-selection-schedule',
                'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest current selection occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-current-selection-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest current selection intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $start = CarbonImmutable::now()->subHour();
            $ledger->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference',
                $start, CarbonImmutable::now()->addHour(), 'digest-current-selection-collection', $actor,
                'open digest for current selection check', 'eligibility.fixture', 'main', 'portal.fixture');
            $this->insertEventOccurrence($event, $definition, $start, $actor, 'digest.current-selection');
            $ledger->addItem($collection, $event, $event->value, 'digest-current-selection-membership', $actor,
                'admit digest item before selection changes');
            $ledger->closeCollection($collection, 1, $actor, 'close digest for current selection check');

            try {
                $composition->execution->materializeClosedCollection(
                    $collection, $delivery, 'email', new NotificationPolicyChannelBinding(
                        CanonicalIdentifier::generate(), 'email', CanonicalIdentifier::generate(), 1, 1,
                    ), CarbonImmutable::now()->addHour(), $actor, 'reject unavailable current selection',
                );
                self::fail('Digest execution materialized delivery without current recipient selection evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Current recipient selection is unavailable.', $exception->getMessage());
            }

            self::assertSame(['notification.worker'], $consumers->calls);
            self::assertFalse(DB::table('communication_notification_deliveries')->where('id', $delivery->value)->exists());
            self::assertSame('processing', DB::table('communication_notification_intents')
                ->where('id', $intent->value)->value('state'));
        });
    }

    public function test_digest_item_is_not_persisted_without_current_admission_evidence(): void
    {
        $ledger = new NotificationDigestLedger;
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $event = CanonicalIdentifier::generate();
        $definition = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ledger, $collection, $occurrence, $intent, $policy, $event,
            $definition, $actor): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-denied-schedule', 'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest denied occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-denied-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest denied intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $start = CarbonImmutable::now()->subHour();
            $ledger->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference',
                $start, CarbonImmutable::now()->addHour(), 'digest-denied-collection', $actor,
                'open digest without live authority', 'eligibility.fixture', 'main', 'portal.fixture');
            $this->insertEventOccurrence($event, $definition, $start, $actor, 'digest.denied.item');

            try {
                $ledger->addItem($collection, $event, 'digest-item', 'digest-denied-membership', $actor,
                    'reject missing live authority');
                self::fail('A digest item was persisted without current admission evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest item eligibility authority is unavailable.', $exception->getMessage());
            }

            self::assertFalse(DB::table('communication_notification_digest_items')
                ->where('collection_id', $collection->value)->exists());
        });
    }

    public function test_digest_execution_rejects_control_character_reasons_before_creating_delivery_work(): void
    {
        $execution = new NotificationDigestExecution(new NotificationTimingLedger, new NotificationDeliveryLedger,
            new FailClosedNotificationDigestItemEligibilityGuard);
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $binding = new NotificationPolicyChannelBinding(
            CanonicalIdentifier::generate(), 'email', CanonicalIdentifier::generate(), 1, 1,
        );

        DB::transaction(function () use ($execution, $delivery, $actor, $binding): void {
            try {
                $execution->materializeClosedCollection(
                    CanonicalIdentifier::generate(), $delivery, 'email', $binding,
                    CarbonImmutable::now()->addHour(), $actor, "dispatch\nreason",
                );
                self::fail('Digest execution accepted a control character in its operation reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest operation reason is invalid.', $exception->getMessage());
            }

            self::assertFalse(DB::table('communication_notification_deliveries')->where('id', $delivery->value)->exists());
        });
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_digest_collection_is_idempotent_deduplicated_and_terminally_closed(): void
    {
        $eligibilityGuard = new AllowNotificationDigestItemEligibilityGuard;
        $ledger = new NotificationDigestLedger($eligibilityGuard);
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $event = CanonicalIdentifier::generate();
        $outOfWindowEvent = CanonicalIdentifier::generate();
        $otherPurposeEvent = CanonicalIdentifier::generate();
        $wrongActorEvent = CanonicalIdentifier::generate();
        $eventDefinition = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use (
            $ledger, $eligibilityGuard, $collection, $occurrence, $intent, $policy, $event, $outOfWindowEvent,
            $otherPurposeEvent, $wrongActorEvent,
            $eventDefinition, $actor,
        ): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-source-schedule', 'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest source occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-source-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest source intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $start = CarbonImmutable::now()->subHour();
            $end = CarbonImmutable::now()->addHour();
            $this->insertEventOccurrence($event, $eventDefinition, $start, $actor, 'digest.event.in-window');
            $this->insertEventOccurrence($outOfWindowEvent, $eventDefinition, $end, $actor, 'digest.event.outside-window');
            $this->insertEventOccurrence($otherPurposeEvent, $eventDefinition, $start, $actor,
                'digest.event.other-purpose', 'account.billing');
            $this->insertEventOccurrence($wrongActorEvent, $eventDefinition, $start, $actor,
                'digest.event.wrong-actor-evidence');
            $ledger->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference', $start, $end,
                'digest-key-1', $actor, 'open digest collection',
                'eligibility.fixture', 'main', 'portal.fixture');
            $ledger->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference', $start, $end,
                'digest-key-1', $actor, 'replay digest collection',
                'eligibility.fixture', 'main', 'portal.fixture');
            $ledger->addItem($collection, $event, 'item-reference-1', 'membership-key-1', $actor,
                'add digest item');
            $ledger->addItem($collection, $event, 'item-reference-1', 'membership-key-1', $actor,
                'replay digest item');
            $eligibilityGuard->actorOverride = CanonicalIdentifier::generate();
            try {
                $ledger->addItem($collection, $wrongActorEvent, 'item-reference-wrong-actor',
                    'membership-key-wrong-actor', $actor, 'reject item evidence for another actor');
                self::fail('Digest evidence for another actor was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest item eligibility evidence binding is unavailable.',
                    $exception->getMessage());
            }
            try {
                $ledger->addItem($collection, $outOfWindowEvent, 'out-of-window-item', 'out-of-window-membership',
                    $actor, 'reject event at exclusive window end');
                self::fail('An event at the exclusive digest window end was admitted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest event is outside its collection window.', $exception->getMessage());
            }
            try {
                $ledger->addItem($collection, $otherPurposeEvent, 'other-purpose-item', 'other-purpose-membership',
                    $actor, 'reject cross-purpose event');
                self::fail('An event from another purpose was admitted to this digest collection.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest event purpose does not match its collection.', $exception->getMessage());
            }
            try {
                $ledger->addItem($collection, $event, 'item-reference-1', 'membership-key-2', $actor,
                    'reject duplicate event under another key');
                self::fail('One event was added twice to the same digest collection.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest event is already a member.', $exception->getMessage());
            }
            self::assertSame(2, $ledger->closeCollection($collection, 1, $actor,
                'close digest collection'));
            self::assertSame(NotificationDigestCollectionState::Closed->value,
                DB::table('communication_notification_digest_collections')->where('id', $collection->value)
                    ->value('state'));
            self::assertSame(1, DB::table('communication_notification_digest_items')
                ->where('collection_id', $collection->value)->count());
            $item = DB::table('communication_notification_digest_items')->where('collection_id', $collection->value)->first();
            self::assertSame('fixture:authorization', $item->authorization_evidence_reference);
            self::assertSame('fixture:classification', $item->classification_evidence_reference);
            self::assertSame('fixture:recipient-eligibility', $item->recipient_eligibility_evidence_reference);
        });
    }

    public function test_database_rejects_duplicate_event_membership_even_with_a_different_key(): void
    {
        $ledger = new NotificationDigestLedger;
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $event = CanonicalIdentifier::generate();
        $definition = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(QueryException::class);

        DB::transaction(function () use ($ledger, $collection, $occurrence, $intent, $policy, $event, $definition, $actor): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-database-guard-schedule',
                'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest database guard occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-database-guard-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest database guard intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $start = CarbonImmutable::now()->subHour();
            $ledger->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference',
                $start, $start->addHour(), 'digest-database-guard', $actor, 'open database guard digest',
                'eligibility.fixture', 'main', 'portal.fixture');
            $this->insertEventOccurrence($event, $definition, $start, $actor, 'digest.database.guard.event');

            foreach (['membership-one', 'membership-two'] as $membership) {
                DB::table('communication_notification_digest_items')->insert([
                    'id' => CanonicalIdentifier::generate()->value, 'collection_id' => $collection->value,
                    'event_occurrence_id' => $event->value, 'item_reference' => 'same-event-item',
                    'authorization_evidence_reference' => 'fixture:authorization',
                    'classification_evidence_reference' => 'fixture:classification',
                    'recipient_eligibility_evidence_reference' => 'fixture:recipient-eligibility',
                    'membership_key' => $membership, 'actor_reference' => $actor->value,
                    'reason' => 'direct duplicate membership regression', 'added_at' => now(),
                ]);
            }
        });
    }

    public function test_digest_items_cannot_be_added_after_terminal_close(): void
    {
        $ledger = new NotificationDigestLedger;
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);
        DB::transaction(function () use ($ledger, $collection, $occurrence, $intent, $policy, $actor): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-source-schedule-2', 'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest source occurrence 2', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-source-intent-2',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest source intent 2', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $ledger->openCollection($collection, $occurrence, $intent, $policy,
                'recipient-reference', CarbonImmutable::now()->subHour(), CarbonImmutable::now()->addHour(),
                'digest-key-2', $actor, 'open second digest');
            $ledger->closeCollection($collection, 1, $actor, 'close second digest');
            $ledger->addItem($collection, CanonicalIdentifier::generate(), 'late-item', 'late-membership', $actor,
                'late digest item');
        });
    }

    public function test_digest_collection_replay_rejects_a_changed_window(): void
    {
        $ledger = new NotificationDigestLedger;
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($ledger, $collection, $occurrence, $intent, $policy, $actor): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-window-schedule', 'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest window source occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-window-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest window source intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $start = CarbonImmutable::parse('2027-01-03T10:00:00Z');
            $end = CarbonImmutable::parse('2027-01-03T11:00:00Z');
            $ledger->openCollection($collection, $occurrence, $intent, $policy,
                'recipient-reference', $start, $end, 'digest-window-key', $actor, 'open digest window');
            $ledger->openCollection($collection, $occurrence, $intent, $policy,
                'recipient-reference', $start->addMinute(), $end, 'digest-window-key', $actor,
                'reject changed digest window');
        });
    }

    public function test_closed_digest_materializes_delivery_then_completes_intent_and_occurrence(): void
    {
        $eligibility = new AllowNotificationDigestItemEligibilityGuard;
        $composition = new NotificationDigestApplicationComposition($eligibility);
        $digest = $composition->ledger;
        $execution = $composition->execution;
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $event = CanonicalIdentifier::generate();
        $secondEvent = CanonicalIdentifier::generate();
        $eventDefinition = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use (
            $digest, $execution, $collection, $occurrence, $intent, $policy, $delivery, $event, $secondEvent,
            $eventDefinition, $actor,
        ): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-execution-schedule', 'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest execution occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-execution-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest execution intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $windowStart = CarbonImmutable::now()->subHour();
            $digest->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference',
                $windowStart, CarbonImmutable::now()->addHour(),
                'digest-execution-key', $actor, 'open executable digest',
                'eligibility.fixture', 'main', 'portal.fixture');
            $this->insertEventOccurrence($event, $eventDefinition, $windowStart, $actor, 'digest.execution.item');
            $this->insertEventOccurrence($secondEvent, $eventDefinition, $windowStart, $actor, 'digest.execution.second-item');
            $digest->addItem($collection, $event, 'digest-execution-item', 'digest-execution-membership', $actor,
                'add executable digest item');
            $digest->addItem($collection, $secondEvent, 'digest-execution-second-item',
                'digest-execution-second-membership', $actor, 'add second executable digest item');
            $digest->closeCollection($collection, 1, $actor, 'close executable digest');
            $validUntil = CarbonImmutable::now()->addHour();
            $binding = $this->channelBinding();
            try {
                $execution->materializeClosedCollection($collection, $delivery, 'sms', $binding,
                    $validUntil, $actor, 'reject digest channel mismatch');
                self::fail('Digest execution accepted a selected channel mismatch.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest delivery boundary is unavailable.', $exception->getMessage());
            }
            $execution->materializeClosedCollection($collection, $delivery, 'email', $binding,
                $validUntil, $actor, 'materialize executable digest');
            $execution->materializeClosedCollection($collection, $delivery, 'email', $binding,
                $validUntil, $actor, 'replay executable digest');
            self::assertSame('pending', DB::table('communication_notification_deliveries')
                ->where('id', $delivery->value)->value('state'));
            $deliveryRow = DB::table('communication_notification_deliveries')->where('id', $delivery->value)->first();
            self::assertSame('eligibility.fixture', $deliveryRow->recipient_eligibility_evidence_reference);
            self::assertSame('main', $deliveryRow->recipient_context_kind);
            self::assertSame('portal.fixture', $deliveryRow->recipient_context_reference);
            self::assertSame('completed', DB::table('communication_notification_intents')
                ->where('id', $intent->value)->value('state'));
            self::assertSame('completed', DB::table('communication_notification_schedule_occurrences')
                ->where('id', $occurrence->value)->value('state'));
            self::assertSame(2, $eligibility->admissionCalls,
                'The composed ledger must admit each item through the configured guard.');
            self::assertSame(4, $eligibility->revalidationCalls,
                'Both initial materialization and completed replay must revalidate every item before returning.');

            $eligibility->revalidatedRecipientEvidence = 'eligibility.revoked';
            try {
                $execution->materializeClosedCollection($collection, $delivery, 'email', $binding,
                    $validUntil, $actor, 'reject replay after recipient eligibility changed');
                self::fail('Completed digest replay bypassed current recipient disclosure validation.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest item disclosure evidence is stale.', $exception->getMessage());
            }
            self::assertSame(5, $eligibility->revalidationCalls,
                'Replay must stop on the first item whose current disclosure evidence changed.');
            self::assertSame('pending', DB::table('communication_notification_deliveries')
                ->where('id', $delivery->value)->value('state'));
        });
    }

    public function test_closed_digest_does_not_create_delivery_when_recipient_eligibility_changed(): void
    {
        $eligibility = new AllowNotificationDigestItemEligibilityGuard;
        $composition = new NotificationDigestApplicationComposition($eligibility);
        $digest = $composition->ledger;
        $execution = $composition->execution;
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $event = CanonicalIdentifier::generate();
        $eventDefinition = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use (
            $digest, $execution, $eligibility, $collection, $occurrence, $intent, $policy, $delivery, $event,
            $eventDefinition, $actor,
        ): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-revalidation-schedule', 'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest revalidation occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-revalidation-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest revalidation intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $start = CarbonImmutable::now()->subHour();
            $digest->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference',
                $start, CarbonImmutable::now()->addHour(), 'digest-revalidation-collection', $actor,
                'open digest for revalidation', 'eligibility.fixture', 'main', 'portal.fixture');
            $this->insertEventOccurrence($event, $eventDefinition, $start, $actor, 'digest.revalidation.item');
            $digest->addItem($collection, $event, $event->value, 'digest-revalidation-membership', $actor,
                'admit digest item');
            $digest->closeCollection($collection, 1, $actor, 'close digest for revalidation');
            $eligibility->revalidatedRecipientEvidence = 'eligibility.revoked';

            try {
                $execution->materializeClosedCollection($collection, $delivery, 'email', $this->channelBinding(),
                    CarbonImmutable::now()->addHour(), $actor, 'reject stale digest recipient');
                self::fail('Digest delivery was materialized after recipient eligibility changed.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest item disclosure evidence is stale.', $exception->getMessage());
            }
            self::assertFalse(DB::table('communication_notification_deliveries')->where('id', $delivery->value)->exists());
            self::assertSame('processing', DB::table('communication_notification_intents')->where('id', $intent->value)->value('state'));
            self::assertSame(1, $eligibility->revalidationCalls);
        });
    }

    public function test_uncomposed_digest_execution_fails_closed_for_nonempty_collection(): void
    {
        $admission = new AllowNotificationDigestItemEligibilityGuard;
        $digest = new NotificationDigestLedger($admission);
        $execution = new NotificationDigestExecution(new NotificationTimingLedger, new NotificationDeliveryLedger,
            new FailClosedNotificationDigestItemEligibilityGuard);
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $event = CanonicalIdentifier::generate();
        $eventDefinition = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use (
            $digest, $execution, $collection, $occurrence, $intent, $policy, $delivery, $event,
            $eventDefinition, $actor,
        ): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-default-guard-schedule',
                'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(),
                'valid_until' => CarbonImmutable::now()->addHour(), 'state' => 'processing', 'revision' => 2,
                'actor_reference' => $actor->value, 'reason' => 'default guard occurrence',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value,
                'policy_version_id' => $policy->value, 'purpose' => 'account.security',
                'idempotency_key' => 'digest-default-guard-intent', 'state' => 'processing', 'revision' => 2,
                'actor_reference' => $actor->value, 'reason' => 'default guard intent',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $start = CarbonImmutable::now()->subHour();
            $digest->openCollection(
                $collection, $occurrence, $intent, $policy, 'recipient-reference', $start,
                CarbonImmutable::now()->addHour(), 'digest-default-guard-collection', $actor,
                'open guarded digest', 'eligibility.fixture', 'main', 'portal.fixture',
            );
            $this->insertEventOccurrence($event, $eventDefinition, $start, $actor, 'digest.default.guard.item');
            $digest->addItem($collection, $event, 'digest-default-guard-item',
                'digest-default-guard-membership', $actor, 'admit guarded digest item');
            $digest->closeCollection($collection, 1, $actor, 'close guarded digest');

            try {
                $execution->materializeClosedCollection(
                    $collection, $delivery, 'email', $this->channelBinding(), CarbonImmutable::now()->addHour(),
                    $actor, 'reject execution without current disclosure guard',
                );
                self::fail('An uncomposed digest execution disclosed an item without current eligibility checks.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification digest item eligibility authority is unavailable.', $exception->getMessage());
            }
            self::assertFalse(DB::table('communication_notification_deliveries')->where('id', $delivery->value)->exists());
        });
    }

    public function test_empty_closed_digest_is_skipped_without_creating_delivery_work(): void
    {
        $digest = new NotificationDigestLedger;
        $execution = new NotificationDigestExecution(new NotificationTimingLedger, new NotificationDeliveryLedger,
            new FailClosedNotificationDigestItemEligibilityGuard);
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $binding = new NotificationPolicyChannelBinding(
            CanonicalIdentifier::generate(), 'email', CanonicalIdentifier::generate(), 1, 1,
        );

        DB::transaction(function () use ($digest, $execution, $collection, $occurrence, $intent, $policy,
            $delivery, $actor, $binding): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'empty-digest-schedule', 'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'empty digest occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'empty-digest-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'empty digest intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $digest->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference',
                CarbonImmutable::now()->subHour(), CarbonImmutable::now()->addHour(),
                'empty-digest-collection', $actor, 'open empty digest');
            $digest->closeCollection($collection, 1, $actor, 'close empty digest');

            $execution->materializeClosedCollection($collection, $delivery, 'email', $binding,
                CarbonImmutable::now()->addHour(), $actor, 'skip empty digest');
            $execution->materializeClosedCollection($collection, $delivery, 'email', $binding,
                CarbonImmutable::now()->addHour(), $actor, 'replay empty digest skip');

            self::assertSame('suppressed', DB::table('communication_notification_intents')
                ->where('id', $intent->value)->value('state'));
            self::assertSame('skipped', DB::table('communication_notification_schedule_occurrences')
                ->where('id', $occurrence->value)->value('state'));
            self::assertFalse(DB::table('communication_notification_deliveries')->where('id', $delivery->value)->exists());
        });
    }

    public function test_completed_digest_replay_rejects_changed_delivery_binding(): void
    {
        $digest = new NotificationDigestLedger;
        $execution = new NotificationDigestExecution(new NotificationTimingLedger, new NotificationDeliveryLedger,
            new FailClosedNotificationDigestItemEligibilityGuard);
        $collection = CanonicalIdentifier::generate();
        $occurrence = CanonicalIdentifier::generate();
        $intent = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $delivery = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $this->expectException(InvalidArgumentException::class);

        DB::transaction(function () use ($digest, $execution, $collection, $occurrence, $intent, $policy, $delivery, $actor): void {
            DB::table('communication_notification_schedule_occurrences')->insert([
                'id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'idempotency_key' => 'digest-replay-binding-schedule',
                'scheduled_for' => CarbonImmutable::now()->subMinute(),
                'eligible_from' => CarbonImmutable::now()->subMinute(), 'valid_until' => CarbonImmutable::now()->addHour(),
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest replay binding occurrence', 'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('communication_notification_intents')->insert([
                'id' => $intent->value, 'occurrence_id' => $occurrence->value, 'policy_version_id' => $policy->value,
                'purpose' => 'account.security', 'idempotency_key' => 'digest-replay-binding-intent',
                'state' => 'processing', 'revision' => 2, 'actor_reference' => $actor->value,
                'reason' => 'digest replay binding intent', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $digest->openCollection($collection, $occurrence, $intent, $policy, 'recipient-reference',
                CarbonImmutable::now()->subHour(), CarbonImmutable::now()->addHour(),
                'digest-replay-binding-key', $actor, 'open replay binding digest',
                'eligibility.fixture', 'main', 'portal.fixture');
            $digest->closeCollection($collection, 1, $actor, 'close replay binding digest');
            $validUntil = CarbonImmutable::now()->addHour();
            $binding = $this->channelBinding();
            $execution->materializeClosedCollection($collection, $delivery, 'email', $binding,
                $validUntil, $actor, 'materialize replay binding digest');
            DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->update(['recipient_reference' => 'changed-recipient-reference']);
            $execution->materializeClosedCollection($collection, $delivery, 'email', $binding,
                $validUntil, $actor, 'reject changed replay binding');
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

                return new ChannelQualificationObservation('digest-test-probe', ChannelQualificationResult::Qualified,
                    $checkedAt, $checkedAt->addHour(), 'fixture:digest-channel:'.$request->selectionGeneration);
            }
        };
        $adapters = new ProviderAdapterRegistry;
        $adapters->register(new ProviderAdapterDefinition('digest-test.email', 1, [
            ProviderChannel::Email->value => [ProviderAdapterCapability::Dispatch,
                ProviderAdapterCapability::DeliveryEvidence, ProviderAdapterCapability::NonDeliveryEvidence],
        ], $probe));
        $store = new ChannelCatalogueStore($this, $adapters);
        $catalogue = $store->register(ProviderChannel::Email, ['label' => 'Synthetic digest test email'],
            $actor, 'register digest test channel');
        $contract = $store->createVersion($catalogue, [
            'adapter_identity' => 'digest-test.email', 'adapter_version' => 1,
            'capabilities' => ['dispatch', 'delivery_evidence', 'non_delivery_evidence'],
            'destination' => 'registered-recipient', 'content' => 'registered-template',
        ], $actor, 'create digest test contract');
        $store->validateVersion($contract, $actor, 'validate digest test contract');
        $store->publishVersion($contract, 1, $actor, 'publish digest test contract');
        $qualification = $store->qualifyVersion($catalogue, 1, $contract, 2, 0, 'test', 'structural_test',
            $actor, 'record digest test qualification observation');
        $applicability = CanonicalIdentifier::generate();
        $impact = CanonicalIdentifier::generate();
        $store->selectEffectiveVersion($catalogue, 1, 0, $contract, 2, $qualification,
            $applicability, $impact, 'test', 'structural_test', $actor, 'select digest test contract');
        $store->activate($catalogue, 1, $qualification, $applicability, 'test', 'structural_test',
            $actor, 'activate digest test channel');

        return (new DatabaseNotificationPolicyChannelBindingResolver)->current($catalogue);
    }

    private function insertEventOccurrence(
        CanonicalIdentifier $occurrence,
        CanonicalIdentifier $definition,
        CarbonImmutable $occurredAt,
        CanonicalIdentifier $actor,
        string $code,
        string $purpose = 'account.security',
    ): void {
        if (! DB::table('communication_event_definitions')->where('id', $definition->value)->exists()) {
            DB::table('communication_event_definitions')->insert([
                'id' => $definition->value, 'code' => 'digest.test.event', 'friendly_name' => 'Digest test event',
                'description' => 'Synthetic digest event fixture.', 'definition' => '{}', 'state' => 'draft',
                'revision' => 1, 'actor_reference' => $actor->value, 'reason' => 'seed digest event fixture',
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('communication_event_occurrences')->insert([
            'id' => $occurrence->value, 'definition_id' => $definition->value, 'definition_revision' => 1,
            'code' => $code, 'source' => 'digest.test', 'producer' => 'digest.test', 'purpose' => $purpose,
            'context' => '{}', 'payload' => '{}', 'occurred_at' => $occurredAt, 'outcome' => 'success',
            'related_record_reference' => null, 'correlation_reference' => null, 'causation_reference' => null,
            'operation_reference' => null, 'actor_reference' => $actor->value, 'reason' => 'seed digest event fixture',
            'recorded_at' => now(),
        ]);
    }
}

/** Synthetic admission facts confined to digest ledger tests. */
final class AllowNotificationDigestItemEligibilityGuard implements \App\Application\Communication\NotificationDigestItemEligibilityGuard
{
    public ?CanonicalIdentifier $actorOverride = null;

    public ?string $revalidatedRecipientEvidence = null;

    public int $admissionCalls = 0;

    public int $revalidationCalls = 0;

    public function admit(
        \App\Application\Communication\NotificationDigestItemEligibilityRequest $request,
    ): \App\Application\Communication\NotificationDigestItemEligibilityEvidence {
        $this->admissionCalls++;

        return $this->evidence($request);
    }

    private function evidence(
        \App\Application\Communication\NotificationDigestItemEligibilityRequest $request,
    ): \App\Application\Communication\NotificationDigestItemEligibilityEvidence {
        return new \App\Application\Communication\NotificationDigestItemEligibilityEvidence(
            $request->collection->value, $request->eventOccurrence->value, $request->itemReference,
            ($this->actorOverride ?? $request->actor)->value,
            $request->recipientReference, $request->contextKind, $request->contextReference, $request->purpose,
            'fixture:authorization', 'fixture:classification', 'fixture:recipient-eligibility',
        );
    }

    public function revalidate(
        \App\Application\Communication\NotificationDigestItemEligibilityRequest $request,
    ): \App\Application\Communication\NotificationDigestItemEligibilityEvidence {
        $this->revalidationCalls++;
        $evidence = $this->evidence($request);
        if ($this->revalidatedRecipientEvidence === null) {
            return $evidence;
        }

        return new \App\Application\Communication\NotificationDigestItemEligibilityEvidence(
            $evidence->collectionReference, $evidence->eventOccurrenceReference, $evidence->itemReference,
            $evidence->actorReference, $evidence->recipientReference, $evidence->contextKind,
            $evidence->contextReference, $evidence->purpose, $evidence->authorizationEvidenceReference,
            $evidence->classificationEvidenceReference, $this->revalidatedRecipientEvidence,
        );
    }
}
