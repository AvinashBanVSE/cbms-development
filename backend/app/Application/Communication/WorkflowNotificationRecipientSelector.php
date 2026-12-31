<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves one explicitly registered workflow participant kind at an exact stage version. */
final readonly class WorkflowNotificationRecipientSelector implements NotificationRecipientSelector
{
    /** @param array<string,string> $participantKindsByCapability */
    public function __construct(
        private NotificationWorkflowRecipientEligibilityReader $eligibility,
        private array $participantKindsByCapability,
    ) {
        if ($participantKindsByCapability === []) {
            throw new InvalidArgumentException('Notification workflow capability mapping is unavailable.');
        }
        foreach ($participantKindsByCapability as $capability => $participantKind) {
            if (! is_string($capability)
                || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $capability) !== 1
                || ! in_array($participantKind, ['eligible_reviewer', 'actual_decision_actor', 'requester'], true)) {
                throw new InvalidArgumentException('Notification workflow capability mapping is unavailable.');
            }
        }
    }

    public function family(): string
    {
        return 'workflow';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        $participantKind = $this->participantKindsByCapability[$request->capability->code] ?? null;
        if ($request->capability->selectorFamily !== $this->family()
            || $participantKind === null
            || $request->workflowReference === null || $request->workflowStageReference === null
            || $request->workflowStageVersion === null) {
            throw new InvalidArgumentException('Notification workflow stage is unavailable.');
        }
        $evidence = $this->eligibility->eligibleParticipants(
            $participantKind,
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
                || $entry->participantKind !== $participantKind
                || $entry->workflowReference !== $request->workflowReference
                || $entry->stageReference !== $request->workflowStageReference
                || $entry->stageVersion !== $request->workflowStageVersion
                || $entry->context !== $request->capability->context
                || $entry->contextReference !== $request->context['reference']
                || $entry->candidate->context !== $request->capability->context
                || $entry->candidate->contextReference !== $request->context['reference']
                || $entry->eligibilityEvidenceReference !== $entry->candidate->eligibilityEvidenceReference) {
                throw new InvalidArgumentException('Notification workflow recipient eligibility is unavailable.');
            }
            $candidates[] = $entry->candidate;
        }

        return $candidates;
    }
}
