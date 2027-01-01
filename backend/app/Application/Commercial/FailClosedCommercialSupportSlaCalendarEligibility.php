<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Carbon\CarbonImmutable;

/** Keeps contractual SLA selection unavailable until a registered calendar verifier is composed. */
final readonly class FailClosedCommercialSupportSlaCalendarEligibility implements CommercialSupportSlaCalendarEligibility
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
    ): bool {
        return false;
    }
}
