<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;

/** Resolves exact assignment-version membership and revalidates current assignee eligibility. */
interface NotificationAssignmentRecipientEligibilityReader
{
    /** @return list<NotificationAssignmentRecipientEligibilityEvidence> */
    public function currentEligibleAssignees(
        string $assignmentReference,
        int $assignmentVersion,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): array;
}
