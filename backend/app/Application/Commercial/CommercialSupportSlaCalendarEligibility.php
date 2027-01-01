<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Carbon\CarbonImmutable;

/** Verifies an exact registered Support calendar binding for accepted commercial SLA terms. */
interface CommercialSupportSlaCalendarEligibility
{
    public function isEligible(
        string $providerContextReference,
        string $productReference,
        string $providerAgreementReference,
        int $providerAgreementVersion,
        string $policyReference,
        string $policyVersion,
        string $calendarReference,
        string $calendarVersion,
        string $timezone,
        CarbonImmutable $at,
    ): bool;
}
