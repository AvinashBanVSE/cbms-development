<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves one explicitly registered workflow participant kind at an exact stage version. */
final readonly class WorkflowNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(
        private NotificationWorkflowRecipientEligibilityReader $eligibility,
        private string $participantKind,
    ) {
        if (! in_array($participantKind, ['eligible_reviewer', 'actual_decision_actor', 'requester'], true)) {
            throw new InvalidArgumentException('Notification workflow participant kind is unavailable.');
        }
    }

    public function family(): string
    {
        return 'workflow';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family()
            || $request->workflowReference === null || $request->workflowStageReference === null
            || $request->workflowStageVersion === null) {
            throw new InvalidArgumentException('Notification workflow stage is unavailable.');
        }
        $evidence = $this->eligibility->eligibleParticipants(
            $this->participantKind,
            $request->workflowReference,
            $request->workflowStageReference,
            $request->workflowStageVersion,
            $request->capability->context,
            $request->context['reference'],
            $request->purpose,
            $request->capability->eventTimeBasis,
            $request->occurredAt,
        );
        if (! array_is_list($evidence)) {
            throw new InvalidArgumentException('Notification workflow recipient eligibility is unavailable.');
        }
        $candidates = [];
        foreach ($evidence as $entry) {
            if (! $entry instanceof NotificationWorkflowRecipientEligibilityEvidence
                || $entry->participantKind !== $this->participantKind
                || $entry->workflowReference !== $request->workflowReference
                || $entry->stageReference !== $request->workflowStageReference
                || $entry->stageVersion !== $request->workflowStageVersion
                || $entry->context !== $request->capability->context
                || $entry->contextReference !== $request->context['reference']
                || $entry->candidate->context !== $request->capability->context
                || $entry->candidate->contextReference !== $request->context['reference']) {
                throw new InvalidArgumentException('Notification workflow recipient eligibility is unavailable.');
            }
            $candidates[] = $entry->candidate;
        }

        return $candidates;
    }
}
