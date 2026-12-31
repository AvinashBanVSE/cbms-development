<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves only current eligible assignees from an exact versioned assignment relation. */
final readonly class AssignmentNotificationRecipientSelector implements NotificationRecipientSelector
{
    public function __construct(private NotificationAssignmentRecipientEligibilityReader $eligibility) {}

    public function family(): string
    {
        return 'assignment';
    }

    public function resolve(NotificationRecipientSelectionRequest $request): array
    {
        if ($request->capability->selectorFamily !== $this->family()
            || $request->assignmentReference === null || $request->assignmentVersion === null) {
            throw new InvalidArgumentException('Notification assignment context is unavailable.');
        }
        $evidence = $this->eligibility->currentEligibleAssignees(
            $request->assignmentReference,
            $request->assignmentVersion,
            $request->capability->context,
            $request->context['reference'],
            $request->purpose,
            $request->capability->eventTimeBasis,
            $request->occurredAt,
        );
        if (! array_is_list($evidence)) {
            throw new InvalidArgumentException('Notification assignment eligibility is unavailable.');
        }
        $candidates = [];
        foreach ($evidence as $entry) {
            if (! $entry instanceof NotificationAssignmentRecipientEligibilityEvidence
                || $entry->assignmentReference !== $request->assignmentReference
                || $entry->assignmentVersion !== $request->assignmentVersion
                || $entry->context !== $request->capability->context
                || $entry->contextReference !== $request->context['reference']
                || $entry->candidate->context !== $request->capability->context
                || $entry->candidate->contextReference !== $request->context['reference']) {
                throw new InvalidArgumentException('Notification assignment eligibility is unavailable.');
            }
            $candidates[] = $entry->candidate;
        }

        return $candidates;
    }
}
