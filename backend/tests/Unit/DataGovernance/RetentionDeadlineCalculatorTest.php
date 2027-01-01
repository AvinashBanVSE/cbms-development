<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RetentionDeadlineCalculator;
use App\Domain\DataGovernance\RetentionPeriod;
use App\Domain\DataGovernance\RetentionTimeUnit;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RetentionDeadlineCalculatorTest extends TestCase
{
    public function test_elapsed_days_are_fixed_twenty_four_hour_periods_from_the_utc_instant(): void
    {
        $deadline = RetentionDeadlineCalculator::fromInstant(
            new DateTimeImmutable('2026-03-01T00:15:00Z'),
            new RetentionPeriod(1, RetentionTimeUnit::ElapsedDays),
        );

        self::assertSame('2026-03-02T00:15:00.000000Z', $deadline->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_calendar_months_use_kolkata_calendar_and_clamp_month_end(): void
    {
        $deadline = RetentionDeadlineCalculator::fromInstant(
            new DateTimeImmutable('2026-01-30T00:00:00Z'),
            new RetentionPeriod(1, RetentionTimeUnit::CalendarMonths),
        );

        self::assertSame('2026-02-28T00:00:00.000000Z', $deadline->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_calendar_years_clamp_leap_day_without_changing_local_time(): void
    {
        $deadline = RetentionDeadlineCalculator::fromInstant(
            new DateTimeImmutable('2024-02-29T06:00:00Z'),
            new RetentionPeriod(1, RetentionTimeUnit::CalendarYears),
        );

        self::assertSame('2025-02-28T06:00:00.000000Z', $deadline->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_date_only_anchor_starts_at_kolkata_midnight_for_calendar_deadlines(): void
    {
        $deadline = RetentionDeadlineCalculator::fromBusinessDate(
            '2026-01-31',
            new RetentionPeriod(1, RetentionTimeUnit::CalendarMonths),
        );

        self::assertSame('2026-02-27T18:30:00.000000Z', $deadline->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_elapsed_days_from_date_only_anchor_add_twenty_four_hours_to_kolkata_midnight(): void
    {
        $deadline = RetentionDeadlineCalculator::fromBusinessDate(
            '2026-01-01',
            new RetentionPeriod(1, RetentionTimeUnit::ElapsedDays),
        );

        self::assertSame('2026-01-01T18:30:00.000000Z', $deadline->format('Y-m-d\TH:i:s.u\Z'));
    }

    public function test_invalid_date_only_anchor_is_rejected(): void
    {
        foreach (['2026-02-30', '2026-01-01trailing'] as $invalidDate) {
            try {
                RetentionDeadlineCalculator::fromBusinessDate(
                    $invalidDate,
                    new RetentionPeriod(1, RetentionTimeUnit::CalendarMonths),
                );
                self::fail('Invalid date-only retention anchor was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Retention date-only anchor is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_unrepresentable_elapsed_deadlines_fail_with_the_domain_error(): void
    {
        foreach ([
            static fn (): DateTimeImmutable => RetentionDeadlineCalculator::fromInstant(
                new DateTimeImmutable('2026-01-01T00:00:00Z'),
                new RetentionPeriod(PHP_INT_MAX, RetentionTimeUnit::ElapsedDays),
            ),
            static fn (): DateTimeImmutable => RetentionDeadlineCalculator::fromBusinessDate(
                '2026-01-01',
                new RetentionPeriod(PHP_INT_MAX, RetentionTimeUnit::ElapsedDays),
            ),
        ] as $calculate) {
            try {
                $calculate();
                self::fail('An unrepresentable retention deadline was returned.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Retention deadline is unavailable.', $exception->getMessage());
            }
        }
    }
}
