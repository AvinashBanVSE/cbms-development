<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\DatabaseNotificationEventOccurrenceReader;
use App\Application\Communication\NotificationEventCatalogueStore;
use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationEventDefinitionState;
use App\Application\Communication\NotificationEventOccurrenceStore;
use App\Application\Communication\NotificationPolicyConfiguration;
use App\Application\Communication\NotificationPolicyEffectiveVersionReader;
use App\Application\Communication\NotificationPolicyRuntimeSelection;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectionService;
use App\Application\Communication\NotificationRecipientSelector;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseNotificationEventOccurrenceReaderTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_registered_consumer_receives_occurrence_bound_to_historical_contract(): void
    {
        $selectionFacts = [
            'account:subject-selection', 'support-assignment:selection', 8,
            'approval-workflow:selection', 'approval-stage:selection', 3,
        ];
        [, $occurrenceId, $occurredAt] = $this->recordOccurrence($selectionFacts);
        $registry = new NotificationRecipientSelectorRegistry;
        $selector = new class implements NotificationRecipientSelector
        {
            public ?CarbonImmutable $occurredAt = null;

            public ?NotificationRecipientSelectionRequest $request = null;

            public function family(): string
            {
                return 'specific_user';
            }

            public function resolve(NotificationRecipientSelectionRequest $request): array
            {
                $this->occurredAt = $request->occurredAt;
                $this->request = $request;

                return [new NotificationRecipientCandidate(
                    'synthetic:user:01', 'main', $request->context['reference'], 'synthetic:owner-membership:01',
                )];
            }
        };
        $registry->registerForCapability($this->capability(), $selector);
        $occurrence = (new DatabaseNotificationEventOccurrenceReader())->forRegisteredConsumer(
            $occurrenceId, 'notification.worker',
        );
        $policy = new NotificationPolicyRuntimeSelection(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            new NotificationPolicyConfiguration(
                $occurrence->definitionId,
                $occurrence->definitionRevision,
                $occurrence->purpose,
                ['mode' => 'selected_entities', 'entity_ids' => [$occurrence->context['reference']]],
                'independent',
                $this->capability()->code,
                ['mode' => 'unconditional'],
                CanonicalIdentifier::generate(),
                CanonicalIdentifier::generate(),
                'immediate',
            ),
            $occurrence->definition,
            1,
            1,
            1,
        );
        $policies = new class($policy) implements NotificationPolicyEffectiveVersionReader
        {
            public function __construct(private NotificationPolicyRuntimeSelection $policy) {}

            public function activeForEvent(CanonicalIdentifier $eventDefinition, int $eventDefinitionRevision,
                string $purpose): array
            {
                return [$this->policy];
            }

            public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection
            {
                return $this->policy;
            }

            public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection
            {
                if ($this->policy->versionId->value !== $version->value) {
                    throw new \InvalidArgumentException('Test effective notification policy version is unavailable.');
                }
                return $this->policy;
            }
        };
        $selection = (new NotificationRecipientSelectionService(
            new DatabaseNotificationEventOccurrenceReader(), $registry, 'notification.worker', $policies,
        ))->selectForEvent($occurrenceId)[0];

        self::assertSame('account.owner.recipient', $selection->recipients->capability);
        self::assertSame('account.security', $selection->recipients->purpose);
        self::assertEquals($occurredAt, $selector->occurredAt);
        self::assertSame($selectionFacts[0], $selector->request?->subjectReference);
        self::assertSame($selectionFacts[1], $selector->request?->assignmentReference);
        self::assertSame($selectionFacts[2], $selector->request?->assignmentVersion);
        self::assertSame($selectionFacts[3], $selector->request?->workflowReference);
        self::assertSame($selectionFacts[4], $selector->request?->workflowStageReference);
        self::assertSame($selectionFacts[5], $selector->request?->workflowStageVersion);
        self::assertSame(['synthetic:user:01'], array_map(
            static fn (NotificationRecipientCandidate $candidate): string => $candidate->reference,
            $selection->recipients->recipients,
        ));
    }

    public function test_unregistered_consumer_cannot_read_occurrence_for_selection(): void
    {
        [, $occurrenceId] = $this->recordOccurrence();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Notification occurrence consumer is not registered.');
        (new DatabaseNotificationEventOccurrenceReader())->forRegisteredConsumer($occurrenceId, 'other.worker');
    }

    public function test_empty_optional_payload_round_trips_as_an_object(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new NotificationEventCatalogueStore($this);
        $event = $catalogue->register('account.owner.pinged', 'Owner pinged', 'Owner ping event',
            $this->emptyPayloadContract(), $actor, 'register owner ping event');
        $catalogue->transition($event, 1, NotificationEventDefinitionState::Active,
            ['review' => 'owner ping event reviewed'], $actor, 'activate reviewed owner ping event');
        $occurrenceId = CanonicalIdentifier::generate();
        (new NotificationEventOccurrenceStore($this))->recordCommitted(
            $occurrenceId, $event, 2, 'account.security',
            ['type' => 'main', 'reference' => CanonicalIdentifier::generate()->value], [],
            CarbonImmutable::now()->addSeconds(5), 'success', null, null, null, null, $actor,
            'record empty owner ping event',
        );

        $loaded = (new DatabaseNotificationEventOccurrenceReader())->forRegisteredConsumer(
            $occurrenceId, 'notification.worker',
        );

        self::assertSame([], $loaded->payload);
    }

    public function test_assignment_and_workflow_selector_facts_round_trip_with_the_immutable_occurrence(): void
    {
        $subject = 'account:subject-01';
        $assignment = 'support-assignment:01';
        $workflow = 'approval-workflow:01';
        $stage = 'approval-stage:02';
        [, $occurrenceId] = $this->recordOccurrence([
            $subject, $assignment, 4, $workflow, $stage, 7,
        ]);

        $loaded = (new DatabaseNotificationEventOccurrenceReader())->forRegisteredConsumer(
            $occurrenceId, 'notification.worker',
        );

        self::assertSame($subject, $loaded->subjectReference);
        self::assertSame($assignment, $loaded->assignmentReference);
        self::assertSame(4, $loaded->assignmentVersion);
        self::assertSame($workflow, $loaded->workflowReference);
        self::assertSame($stage, $loaded->workflowStageReference);
        self::assertSame(7, $loaded->workflowStageVersion);
        $request = $loaded->recipientSelectionRequest(
            $this->capability(), consumerReference: 'notification.worker',
        );
        self::assertSame($subject, $request->subjectReference);
        self::assertSame($assignment, $request->assignmentReference);
        self::assertSame(4, $request->assignmentVersion);
        self::assertSame($workflow, $request->workflowReference);
        self::assertSame($stage, $request->workflowStageReference);
        self::assertSame(7, $request->workflowStageVersion);
    }

    public function test_partial_assignment_or_workflow_selection_facts_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Notification occurrence assignment version is unavailable.');
        $this->recordOccurrence([null, 'support-assignment:missing-version']);
    }

    public function test_occurrence_replay_rejects_changed_selection_facts(): void
    {
        [$event, $occurrenceId, $occurredAt] = $this->recordOccurrence([
            null, 'support-assignment:immutable', 2,
        ]);
        $loaded = (new DatabaseNotificationEventOccurrenceReader())->forRegisteredConsumer(
            $occurrenceId, 'notification.worker',
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Notification event occurrence identity conflicts with its payload.');
        (new NotificationEventOccurrenceStore($this))->recordCommitted(
            $occurrenceId,
            $event,
            $loaded->definitionRevision,
            $loaded->purpose,
            $loaded->context,
            $loaded->payload,
            $occurredAt,
            $loaded->outcome,
            $loaded->relatedRecordReference,
            null,
            null,
            null,
            CanonicalIdentifier::generate(),
            'reject changed assignment version replay',
            null,
            'support-assignment:immutable',
            3,
        );
    }

    /** @param list<mixed> $selectionFacts */
    private function recordOccurrence(array $selectionFacts = []): array
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new NotificationEventCatalogueStore($this);
        $event = $catalogue->register('account.owner.created', 'Owner created', 'Owner creation event',
            $this->contract(), $actor, 'register owner event');
        $catalogue->transition($event, 1, NotificationEventDefinitionState::Active,
            ['review' => 'event contract reviewed'], $actor, 'activate reviewed owner event');
        $occurrence = CanonicalIdentifier::generate();
        $occurredAt = CarbonImmutable::now()->utc()->addSeconds(5);
        (new NotificationEventOccurrenceStore($this))->recordCommitted(
            $occurrence,
            $event,
            2,
            'account.security',
            ['type' => 'main', 'reference' => CanonicalIdentifier::generate()->value],
            ['owner_id' => CanonicalIdentifier::generate()->value],
            $occurredAt,
            'success',
            null,
            null,
            null,
            null,
            $actor,
            'record committed owner event',
            ...$selectionFacts,
        );

        return [$event, $occurrence, $occurredAt];
    }

    private function capability(): NotificationRecipientCapabilityContract
    {
        return new NotificationRecipientCapabilityContract(
            'account.owner.recipient', 'specific_user', 'main', 'account.security',
            'current verified user', 'authoritative user identity',
        );
    }

    private function contract(): NotificationEventDefinitionContract
    {
        return new NotificationEventDefinitionContract('accounts', 'accounts.owner', ['main'], [
            'owner_id' => ['type' => 'uuid', 'classification' => 'sensitive', 'source' => 'accounts',
                'allowed_purposes' => ['account.security'], 'required' => true],
        ], [], ['account.owner.recipient'], [], ['notification.worker'], ['account.security'], 'sensitive', [
            'account.owner.recipient' => [
                'selector_family' => 'specific_user', 'context' => 'main', 'purpose' => 'account.security',
                'eligibility' => 'current verified user', 'data_access' => 'authoritative user identity',
                'event_time_basis' => 'event',
            ],
        ]);
    }

    private function emptyPayloadContract(): NotificationEventDefinitionContract
    {
        return new NotificationEventDefinitionContract('accounts', 'accounts.owner', ['main'], [], [], [], [],
            ['notification.worker'], ['account.security'], 'normal');
    }
}
