<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use Carbon\CarbonImmutable;
use App\Application\Communication\NotificationWorkflowRecipientEligibilityEvidence;
use App\Application\Communication\NotificationWorkflowRecipientEligibilityReader;
use App\Application\Communication\WorkflowNotificationRecipientSelector;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class WorkflowNotificationRecipientSelectorTest extends TestCase
{
    public function test_registry_resolves_exact_registered_workflow_participants_and_stage_version(): void
    {
        $candidate = new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ab', 'organization', 'org-1', 'reviewer:synthetic',
        );
        $reader = new class($candidate) implements NotificationWorkflowRecipientEligibilityReader
        {
            public array $received = [];

            public function __construct(private readonly NotificationRecipientCandidate $candidate) {}

            public function eligibleParticipants(string $participantKind, string $workflowReference, string $stageReference, int $stageVersion, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                $this->received = [$participantKind, $workflowReference, $stageReference, $stageVersion,
                    $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return [new NotificationWorkflowRecipientEligibilityEvidence(
                    $this->candidate, $participantKind, $workflowReference, $stageReference, $stageVersion,
                    $context, $contextReference, 'reviewer:synthetic',
                )];
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request();
        $registry->registerForCapability($request->capability, new WorkflowNotificationRecipientSelector($reader, [
            'support.workflow_reviewer' => 'eligible_reviewer',
        ]));

        $selection = $registry->resolve($request);

        self::assertSame([$candidate], $selection->recipients);
        self::assertSame([
            'eligible_reviewer', 'workflow:01JWORKFLOW', 'stage:review', 7,
            'organization', 'org-1', 'support.communication', 'current_authorized', null,
        ], $reader->received);
    }

    public function test_stale_stage_or_decision_actor_substitution_is_rejected(): void
    {
        $reader = new class implements NotificationWorkflowRecipientEligibilityReader
        {
            public function eligibleParticipants(string $participantKind, string $workflowReference, string $stageReference, int $stageVersion, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                return [new NotificationWorkflowRecipientEligibilityEvidence(
                    new NotificationRecipientCandidate(
                        '018f2b1a-9c10-7abc-8def-0123456789ab', $context, $contextReference, 'reviewer:synthetic',
                    ), 'actual_decision_actor', $workflowReference, $stageReference, $stageVersion - 1,
                    $context, $contextReference, 'decision:synthetic',
                )];
            }
        };

        $this->expectExceptionMessage('Notification workflow recipient eligibility is unavailable.');
        (new WorkflowNotificationRecipientSelector($reader, [
            'support.workflow_reviewer' => 'eligible_reviewer',
        ]))->resolve($this->request());
    }

    public function test_candidate_evidence_must_match_its_workflow_participant_evidence(): void
    {
        $reader = new class implements NotificationWorkflowRecipientEligibilityReader
        {
            public function eligibleParticipants(string $participantKind, string $workflowReference,
                string $stageReference, int $stageVersion, string $context, string $contextReference,
                string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                return [new NotificationWorkflowRecipientEligibilityEvidence(
                    new NotificationRecipientCandidate(
                        '018f2b1a-9c10-7abc-8def-0123456789ab', $context, $contextReference, 'candidate:evidence',
                    ), $participantKind, $workflowReference, $stageReference, $stageVersion,
                    $context, $contextReference, 'workflow:evidence',
                )];
            }
        };

        $this->expectExceptionMessage('Notification workflow recipient eligibility is unavailable.');
        (new WorkflowNotificationRecipientSelector($reader, [
            'support.workflow_reviewer' => 'eligible_reviewer',
        ]))->resolve($this->request());
    }

    public function test_missing_stage_binding_fails_closed_before_reader(): void
    {
        $reader = new class implements NotificationWorkflowRecipientEligibilityReader
        {
            public function eligibleParticipants(string $participantKind, string $workflowReference, string $stageReference, int $stageVersion, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                throw new InvalidArgumentException('Missing workflow stage reached eligibility reader.');
            }
        };

        $this->expectExceptionMessage('Notification workflow stage is unavailable.');
        (new WorkflowNotificationRecipientSelector($reader, [
            'support.workflow_reviewer' => 'eligible_reviewer',
        ]))
            ->resolve($this->request(workflow: null, stage: null, version: null));
    }

    public function test_one_registered_workflow_family_dispatches_each_capability_to_its_exact_participant_kind(): void
    {
        $reader = new class implements NotificationWorkflowRecipientEligibilityReader
        {
            /** @var list<string> */
            public array $participantKinds = [];

            public function eligibleParticipants(string $participantKind, string $workflowReference, string $stageReference, int $stageVersion, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                $this->participantKinds[] = $participantKind;
                $candidate = new NotificationRecipientCandidate(
                    '018f2b1a-9c10-7abc-8def-0123456789ab', $context, $contextReference,
                    'workflow:'.$participantKind,
                );

                return [new NotificationWorkflowRecipientEligibilityEvidence(
                    $candidate, $participantKind, $workflowReference, $stageReference, $stageVersion,
                    $context, $contextReference, 'workflow:'.$participantKind,
                )];
            }
        };
        $selector = new WorkflowNotificationRecipientSelector($reader, [
            'support.workflow_reviewer' => 'eligible_reviewer',
            'support.workflow_requester' => 'requester',
            'support.workflow_decision_actor' => 'actual_decision_actor',
        ]);

        $selector->resolve($this->request('support.workflow_reviewer'));
        $selector->resolve($this->request('support.workflow_requester'));
        $selector->resolve($this->request('support.workflow_decision_actor'));

        self::assertSame(['eligible_reviewer', 'requester', 'actual_decision_actor'], $reader->participantKinds);
    }

    public function test_unregistered_workflow_capability_is_rejected_without_reader_access(): void
    {
        $reader = new class implements NotificationWorkflowRecipientEligibilityReader
        {
            public function eligibleParticipants(string $participantKind, string $workflowReference, string $stageReference, int $stageVersion, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                throw new InvalidArgumentException('Unregistered workflow capability reached its reader.');
            }
        };

        $this->expectExceptionMessage('Notification workflow stage is unavailable.');
        (new WorkflowNotificationRecipientSelector($reader, [
            'support.workflow_reviewer' => 'eligible_reviewer',
        ]))->resolve($this->request('support.workflow_requester'));
    }

    private function request(string $capabilityCode = 'support.workflow_reviewer', ?string $workflow = 'workflow:01JWORKFLOW', ?string $stage = 'stage:review', ?int $version = 7): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            $capabilityCode, 'workflow', 'organization', 'support.communication',
            'current eligible workflow reviewer', 'safe current support projection', 'current_authorized',
        );
        $event = new NotificationEventDefinitionContract(
            'support', 'support.approval', ['organization'], [
                'event' => [
                    'type' => 'text', 'classification' => 'normal', 'source' => 'support',
                    'allowed_purposes' => ['support.communication'], 'required' => true,
                ],
            ], [], [$capabilityCode], [], ['support.notification'], ['support.communication'], 'sensitive', [
                $capabilityCode => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'support.communication',
            ['type' => 'organization', 'reference' => 'org-1'], ['event' => 'workflow-change'],
            workflowReference: $workflow,
            workflowStageReference: $stage,
            workflowStageVersion: $version,
        );
    }
}
