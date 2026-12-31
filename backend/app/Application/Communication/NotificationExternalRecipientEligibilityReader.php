<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;

/** Resolves a verified external identity and eligible destination without granting a CBMS account or authority. */
interface NotificationExternalRecipientEligibilityReader
{
    public function verifiedCandidate(
        string $externalRecipientReference,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): ?NotificationRecipientCandidate;
}
