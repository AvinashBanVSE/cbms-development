<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Support\SupportSlaCountableIntervalCalculator;
use App\Application\Support\SupportSlaInterval;
use App\Application\Support\SupportSlaThresholdPolicy;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Customer contractual SLA only. No upstream OLA or compensation follows from this selection. */
final readonly class CommercialSupportSla
{
    public function __construct(
        public string $termsReference,
        public string $providerAgreementReference,
        public int $providerAgreementVersion,
        public string $policyReference,
        public string $policyVersion,
        public string $calendarReference,
        public string $calendarVersion,
        public SupportSlaThresholdPolicy $policy,
    ) {}

    /**
     * @param  list<SupportSlaInterval>  $countable
     * @param  list<SupportSlaInterval>  $waits
     */
    public function seconds(string $calendar, string $version, string $timezone,
        CarbonImmutable $start, CarbonImmutable $end, array $countable, array $waits): int
    {
        if ($calendar !== $this->calendarReference || $version !== $this->calendarVersion
            || $timezone !== 'Asia/Kolkata') {
            throw new InvalidArgumentException('Support contract calendar is unavailable.');
        }

        return (new SupportSlaCountableIntervalCalculator)->secondsForPolicy(
            $this->policy, $start, $end, $countable, $waits,
        );
    }
}
