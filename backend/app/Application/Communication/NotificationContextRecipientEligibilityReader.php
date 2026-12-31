<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;

/** Resolves recipients eligible in one exact context without implicit hierarchy expansion. */
interface NotificationContextRecipientEligibilityReader
{
    /** @return list<NotificationRecipientCandidate> */
    public function eligibleInExactContext(
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): array;
}
