<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Resolves current eligible members of one exact registered role and context. */
interface NotificationRoleRecipientEligibilityReader
{
    /** @return list<NotificationRecipientCandidate> */
    public function eligibleCandidates(
        string $roleReference,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
    ): array;
}
