<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;

/** Resolves an occurrence actor or subject only when independently eligible in the exact context. */
interface NotificationActorSubjectEligibilityReader
{
    public function eligibleCandidate(
        string $referenceKind,
        string $reference,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): ?NotificationRecipientCandidate;
}
