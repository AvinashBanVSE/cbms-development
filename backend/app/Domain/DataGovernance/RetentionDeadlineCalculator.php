<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Time\CanonicalTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;

/** Calculates an evaluation deadline; it never schedules or executes retention work. */
final class RetentionDeadlineCalculator
{
    public static function fromInstant(DateTimeInterface $anchor, RetentionPeriod $period): DateTimeImmutable
    {
        $utc = DateTimeImmutable::createFromInterface($anchor)->setTimezone(new DateTimeZone('UTC'));

        return match ($period->unit) {
            RetentionTimeUnit::ElapsedDays => $utc->add(new \DateInterval('P'.$period->amount.'D')),
            RetentionTimeUnit::CalendarMonths => self::addCalendarMonths($utc, $period->amount)
                ->setTimezone(new DateTimeZone('UTC')),
            RetentionTimeUnit::CalendarYears => self::addCalendarYears($utc, $period->amount)
                ->setTimezone(new DateTimeZone('UTC')),
        };
    }

    /** Date-only anchors are interpreted at the start of that Asia/Kolkata calendar date. */
    public static function fromBusinessDate(string $anchorDate, RetentionPeriod $period): DateTimeImmutable
    {
        $timezone = new DateTimeZone(CanonicalTime::DISPLAY_TIME_ZONE);
        $anchor = DateTimeImmutable::createFromFormat('!Y-m-d', $anchorDate, $timezone);
        $parseErrors = DateTimeImmutable::getLastErrors();
        if ($anchor === false
            || ($parseErrors !== false && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0))
            || $anchor->format('Y-m-d') !== $anchorDate) {
            throw new InvalidArgumentException('Retention date-only anchor is unavailable.');
        }

        return match ($period->unit) {
            RetentionTimeUnit::ElapsedDays => $anchor->setTimezone(new DateTimeZone('UTC'))
                ->add(new \DateInterval('P'.$period->amount.'D')),
            RetentionTimeUnit::CalendarMonths => self::addCalendarMonths($anchor, $period->amount)
                ->setTimezone(new DateTimeZone('UTC')),
            RetentionTimeUnit::CalendarYears => self::addCalendarYears($anchor, $period->amount)
                ->setTimezone(new DateTimeZone('UTC')),
        };
    }

    private static function addCalendarMonths(DateTimeImmutable $anchor, int $months): DateTimeImmutable
    {
        $local = $anchor->setTimezone(new DateTimeZone(CanonicalTime::DISPLAY_TIME_ZONE));
        $baseMonthIndex = ((int) $local->format('Y') * 12) + ((int) $local->format('n') - 1);
        if ($months > PHP_INT_MAX - $baseMonthIndex) {
            throw new InvalidArgumentException('Retention deadline is unavailable.');
        }
        $monthIndex = $baseMonthIndex + $months;
        $year = intdiv($monthIndex, 12);
        $month = ($monthIndex % 12) + 1;

        return self::setClampedCalendarDate($local, $year, $month);
    }

    private static function addCalendarYears(DateTimeImmutable $anchor, int $years): DateTimeImmutable
    {
        $local = $anchor->setTimezone(new DateTimeZone(CanonicalTime::DISPLAY_TIME_ZONE));
        $baseYear = (int) $local->format('Y');
        if ($years > PHP_INT_MAX - $baseYear) {
            throw new InvalidArgumentException('Retention deadline is unavailable.');
        }

        return self::setClampedCalendarDate(
            $local,
            $baseYear + $years,
            (int) $local->format('n'),
        );
    }

    private static function setClampedCalendarDate(
        DateTimeImmutable $anchor,
        int $year,
        int $month,
    ): DateTimeImmutable {
        if ($year < 1 || $month < 1 || $month > 12) {
            throw new InvalidArgumentException('Retention deadline is unavailable.');
        }

        $firstOfMonth = $anchor->setDate($year, $month, 1);
        $lastDay = (int) $firstOfMonth->modify('last day of this month')->format('j');
        $day = min((int) $anchor->format('j'), $lastDay);

        return $firstOfMonth->setDate($year, $month, $day);
    }
}
