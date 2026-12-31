<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\AssignmentNotificationRecipientSelector;
use App\Application\Communication\NotificationAssignmentRecipientEligibilityEvidence;
use App\Application\Communication\NotificationAssignmentRecipientEligibilityReader;
use App\Application\Communication\NotificationEventDefinitionContract;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientSelectionRequest;
use App\Application\Communication\NotificationRecipientSelectorRegistry;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class AssignmentNotificationRecipientSelectorTest extends TestCase
{
    public function test_registry_resolves_current_assignee_for_exact_assignment_version(): void
    {
        $assignment = 'assignment:01JASSIGNMENT';
        $candidate = new NotificationRecipientCandidate(
            '018f2b1a-9c10-7abc-8def-0123456789ab', 'organization', 'org-1', 'assignee:synthetic',
        );
        $reader = new class($candidate, $assignment) implements NotificationAssignmentRecipientEligibilityReader
        {
            public array $received = [];

            public function __construct(
                private readonly NotificationRecipientCandidate $candidate,
                private readonly string $assignment,
            ) {}

            public function currentEligibleAssignees(string $assignmentReference, int $assignmentVersion, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                $this->received = [$assignmentReference, $assignmentVersion, $context, $contextReference, $purpose, $eventTimeBasis, $occurredAt];

                return [new NotificationAssignmentRecipientEligibilityEvidence(
                    $this->candidate, $this->assignment, 4, $context, $contextReference, 'assignee:synthetic',
                )];
            }
        };
        $registry = new NotificationRecipientSelectorRegistry;
        $request = $this->request($assignment, 4);
        $registry->registerForCapability($request->capability, new AssignmentNotificationRecipientSelector($reader));

        $selection = $registry->resolve($request);

        self::assertSame([$candidate], $selection->recipients);
        self::assertSame([$assignment, 4, 'organization', 'org-1', 'support.communication', 'current_authorized', null], $reader->received);
    }

    public function test_stale_assignment_version_is_rejected(): void
    {
        $reader = new class implements NotificationAssignmentRecipientEligibilityReader
        {
            public function currentEligibleAssignees(string $assignmentReference, int $assignmentVersion, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                return [new NotificationAssignmentRecipientEligibilityEvidence(
                    new NotificationRecipientCandidate(
                        '018f2b1a-9c10-7abc-8def-0123456789ab', $context, $contextReference, 'assignee:synthetic',
                    ), $assignmentReference, $assignmentVersion + 1, $context, $contextReference, 'assignee:synthetic',
                )];
            }
        };

        $this->expectExceptionMessage('Notification assignment eligibility is unavailable.');
        (new AssignmentNotificationRecipientSelector($reader))->resolve($this->request('assignment:01JASSIGNMENT', 4));
    }

    public function test_missing_assignment_reference_and_version_fail_closed(): void
    {
        $reader = new class implements NotificationAssignmentRecipientEligibilityReader
        {
            public function currentEligibleAssignees(string $assignmentReference, int $assignmentVersion, string $context, string $contextReference, string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): array
            {
                throw new InvalidArgumentException('Missing assignment reached eligibility reader.');
            }
        };

        $this->expectExceptionMessage('Notification assignment context is unavailable.');
        (new AssignmentNotificationRecipientSelector($reader))->resolve($this->request(null, null));
    }

    private function request(?string $assignment, ?int $version): NotificationRecipientSelectionRequest
    {
        $capability = new NotificationRecipientCapabilityContract(
            'support.assigned_agent', 'assignment', 'organization', 'support.communication',
            'current eligible assignee', 'safe current support projection', 'current_authorized',
        );
        $event = new NotificationEventDefinitionContract(
            'support', 'support.ticket', ['organization'], [
                'event' => [
                    'type' => 'text', 'classification' => 'normal', 'source' => 'support',
                    'allowed_purposes' => ['support.communication'], 'required' => true,
                ],
            ], [], ['support.assigned_agent'], [], ['support.notification'], ['support.communication'], 'sensitive', [
                'support.assigned_agent' => $capability->toArray(),
            ],
        );

        return new NotificationRecipientSelectionRequest(
            $event, $capability, 'support.communication',
            ['type' => 'organization', 'reference' => 'org-1'], ['event' => 'assignment-change'],
            assignmentReference: $assignment,
            assignmentVersion: $version,
        );
    }
}
