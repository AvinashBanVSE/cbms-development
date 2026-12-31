<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Resolves an explicit account only when its current exact-context eligibility is authoritative. */
interface NotificationSpecificUserEligibilityReader
{
    public function eligibleCandidate(
        string $accountReference,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
    ): ?NotificationRecipientCandidate;
}
