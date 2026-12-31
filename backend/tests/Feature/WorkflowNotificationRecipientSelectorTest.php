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
        $registry->register(new WorkflowNotificationRecipientSelector($reader, 'eligible_reviewer'));

        $selection = $registry->resolve($this->request());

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
        (new WorkflowNotificationRecipientSelector($reader, 'eligible_reviewer'))->resolve($this->request());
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
        (new WorkflowNotificationRecipientSelector($reader, 'eligible_reviewer'))
            ->resolve($this->request(workflow: null, stage: null, version: null));
    }

    private function request(?string $workflow = 'workflow:01JWORKFLOW', ?string $stage = 'stage:review', ?int $version = 7): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'support.workflow_reviewer', 'workflow', 'organization', 'support.communication',
            'current eligible workflow reviewer', 'safe current support projection', 'current_authorized',
        );
        $event = new NotificationEventDefinitionContract(
            'support', 'support.approval', ['organization'], [
                'event' => [
                    'type' => 'text', 'classification' => 'normal', 'source' => 'support',
                    'allowed_purposes' => ['support.communication'], 'required' => true,
                ],
            ], [], ['support.workflow_reviewer'], [], ['support.notification'], ['support.communication'], 'sensitive', [
                'support.workflow_reviewer' => $capability->toArray(),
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
