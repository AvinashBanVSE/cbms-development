<?php

declare(strict_types=1);

namespace Tests\Unit\Commercial;

use App\Application\Commercial\FailClosedCommercialSupportSlaCalendarEligibility;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class FailClosedCommercialSupportSlaCalendarEligibilityTest extends TestCase
{
    public function test_uncomposed_calendar_verification_never_approves_a_contractual_sla(): void
    {
        $eligible = (new FailClosedCommercialSupportSlaCalendarEligibility)->isEligible(
            'provider.main', 'customer.support-plan', 'agreement.support-provider', 1,
            'policy.premium', 'v1', 'calendar.premium', 'v1', 'Asia/Kolkata',
            CarbonImmutable::parse('2028-02-01T00:00:00Z'),
        );

        self::assertFalse($eligible);
    }
}
