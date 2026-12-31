<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Support\SupportSlaCountableIntervalCalculator;
use App\Application\Support\SupportSlaCalendarDefinition;
use App\Application\Support\SupportSlaCycleType;
use App\Application\Support\SupportSlaInterval;
use App\Application\Support\SupportSlaIntervalEvidence;
use App\Application\Support\SupportSlaThresholdPolicy;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SupportSlaThresholdPolicyTest extends TestCase
{
    public function test_default_thresholds_warn_at_exact_target_without_declaring_breach(): void
    {
        $policy = new SupportSlaThresholdPolicy(
            SupportSlaCycleType::Resolution, 100, SupportSlaThresholdPolicy::defaultThresholds(), false,
        );

        self::assertSame(['0.5000'], $policy->reachedThresholds(50));
        self::assertSame(['0.5000', '0.7500', '0.9000', '1.0000'], $policy->reachedThresholds(100));
        self::assertFalse($policy->isBreached(100));
        self::assertTrue($policy->isBreached(101));
    }

    public function test_configurable_thresholds_are_normalized_and_reached_once(): void
    {
        $policy = new SupportSlaThresholdPolicy(
            SupportSlaCycleType::FirstMeaningfulResponse, 200, ['0.25', '0.7500'], true,
        );

        self::assertSame(['0.2500'], $policy->reachedThresholds(50));
        self::assertSame(['0.2500', '0.7500'], $policy->reachedThresholds(150));
        self::assertTrue($policy->customerWaitPauses);
    }

    public function test_large_sla_targets_use_exact_overflow_safe_threshold_cutoffs(): void
    {
        $target = PHP_INT_MAX;
        $policy = new SupportSlaThresholdPolicy(
            SupportSlaCycleType::Resolution, $target, ['0.9000', '1.0000'], false,
        );
        // 0.9 is exactly 9/10; split quotient/remainder to keep this oracle
        // independent from the production four-decimal threshold calculation.
        $cutoff = (intdiv($target, 10) * 9) + intdiv((($target % 10) * 9) + 9, 10);

        self::assertSame([], $policy->reachedThresholds($cutoff - 1));
        self::assertSame(['0.9000'], $policy->reachedThresholds($cutoff));
        self::assertSame(['0.9000', '1.0000'], $policy->reachedThresholds($target));
    }

    public function test_countable_seconds_exclude_only_enabled_customer_wait_intervals(): void
    {
        $calculator = new SupportSlaCountableIntervalCalculator;
        $start = CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata');
        $end = CarbonImmutable::parse('2027-01-04 17:00:00 Asia/Kolkata');
        $windows = [
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 12:00:00 Asia/Kolkata'),
            ),
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 13:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 17:00:00 Asia/Kolkata'),
            ),
        ];
        $pauses = [
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 10:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 11:00:00 Asia/Kolkata'),
            ),
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 15:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 16:00:00 Asia/Kolkata'),
            ),
        ];

        self::assertSame(25200, $calculator->secondsBetween($start, $end, $windows, $pauses, false));
        self::assertSame(18000, $calculator->secondsForPolicy(
            new SupportSlaThresholdPolicy(SupportSlaCycleType::Resolution, 28800, [], true),
            $start, $end, $windows, $pauses,
        ));
    }

    public function test_evidence_calculation_unions_overlapping_countable_and_pause_intervals(): void
    {
        $calculator = new SupportSlaCountableIntervalCalculator;
        $countable = [
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 11:00:00 Asia/Kolkata'),
            ),
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 10:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 12:00:00 Asia/Kolkata'),
            ),
        ];
        $pauses = [
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 10:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 11:00:00 Asia/Kolkata'),
            ),
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 10:30:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 11:30:00 Asia/Kolkata'),
            ),
        ];
        $evidence = new SupportSlaIntervalEvidence($countable, $pauses);

        self::assertSame(10800, $calculator->secondsForEvidence($evidence, false));
        self::assertSame(5400, $calculator->secondsForEvidence($evidence, true));
    }

    public function test_interval_evidence_digest_is_canonical_for_equivalent_overlapping_windows(): void
    {
        $first = new SupportSlaIntervalEvidence([
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 10:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 12:00:00 Asia/Kolkata'),
            ),
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 11:00:00 Asia/Kolkata'),
            ),
        ], [
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 15:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 16:00:00 Asia/Kolkata'),
            ),
        ]);
        $equivalent = new SupportSlaIntervalEvidence([
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 12:00:00 Asia/Kolkata'),
            ),
        ], [
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 15:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 16:00:00 Asia/Kolkata'),
            ),
        ]);

        self::assertCount(1, $first->countableIntervals);
        self::assertSame($equivalent->canonicalJson(), $first->canonicalJson());
        self::assertSame($equivalent->digest(), $first->digest());
    }

    public function test_zero_or_duplicate_thresholds_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SupportSlaThresholdPolicy(SupportSlaCycleType::Resolution, 100, ['0', '0.5000'], false);
    }

    public function test_versioned_ist_calendar_applies_weekly_hours_and_explicit_holidays(): void
    {
        $calendar = new SupportSlaCalendarDefinition('calendar-india', 'v3', [
            1 => [['start' => '09:00', 'end' => '12:00'], ['start' => '13:00', 'end' => '17:00']],
            2 => [['start' => '09:00', 'end' => '17:00']],
        ], ['2027-01-04']);
        $intervals = $calendar->intervalsBetween(
            CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
            CarbonImmutable::parse('2027-01-05 11:00:00 Asia/Kolkata'),
        );

        self::assertCount(1, $intervals);
        self::assertSame('2027-01-05T03:30:00.000000Z', $intervals[0]->start->format('Y-m-d\\TH:i:s.u\\Z'));
        self::assertSame('2027-01-05T05:30:00.000000Z', $intervals[0]->end->format('Y-m-d\\TH:i:s.u\\Z'));
    }

    public function test_calendar_rejects_overlapping_or_reversed_hours(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SupportSlaCalendarDefinition('calendar-india', 'v3', [
            1 => [['start' => '09:00', 'end' => '12:00'], ['start' => '11:00', 'end' => '17:00']],
        ]);
    }

    public function test_calendar_identity_rejects_all_control_characters(): void
    {
        foreach (["calendar-\x01", "calendar-\x7F"] as $reference) {
            try {
                new SupportSlaCalendarDefinition($reference, 'v3', []);
                self::fail('A control character was accepted in the calendar reference.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support SLA calendar definition is unavailable.', $exception->getMessage());
            }
        }

        foreach (["v\x01", "v\x7F"] as $version) {
            try {
                new SupportSlaCalendarDefinition('calendar-india', $version, []);
                self::fail('A control character was accepted in the calendar version.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support SLA calendar definition is unavailable.', $exception->getMessage());
            }
        }
    }
}
