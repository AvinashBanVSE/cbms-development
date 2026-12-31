<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;

/** Resolves the current explicitly designated eligible account for one exact entity context. */
interface NotificationDesignatedAdministratorEligibilityReader
{
    public function designatedAdministrator(
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): ?NotificationRecipientCandidate;
}
