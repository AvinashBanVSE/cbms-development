<?php

declare(strict_types=1);

namespace App\Application\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Immutable caller-supplied calendar version used to derive countable SLA intervals. */
final readonly class SupportSlaCalendarDefinition
{
    public const TIMEZONE = 'Asia/Kolkata';

    /** @var array<int,list<array{start:string,end:string}>> */
    private array $weeklyHours;

    /** @var list<string> */
    private array $holidays;

    /**
     * @param array<int,list<array{start:string,end:string}>> $weeklyHours ISO weekday to ordered local-time windows
     * @param list<string> $holidays Explicitly supplied local calendar dates; no regional facts are inferred
     */
    public function __construct(
        public string $reference,
        public string $version,
        array $weeklyHours,
        array $holidays = [],
    ) {
        if ($reference === '' || trim($reference) !== $reference || mb_strlen($reference) > 150
            || preg_match('/[\x00-\x1F\x7F]/', $reference) === 1
            || $version === '' || trim($version) !== $version || mb_strlen($version) > 80
            || preg_match('/[\x00-\x1F\x7F]/', $version) === 1 || ! array_is_list($holidays)) {
            throw new InvalidArgumentException('Support SLA calendar definition is unavailable.');
        }

        $normalized = [];
        foreach ($weeklyHours as $weekday => $windows) {
            if (! is_int($weekday) || $weekday < 1 || $weekday > 7 || ! is_array($windows) || ! array_is_list($windows)) {
                throw new InvalidArgumentException('Support SLA calendar hours are unavailable.');
            }
            $previousEnd = null;
            $normalized[$weekday] = [];
            foreach ($windows as $window) {
                if (! is_array($window) || array_diff(array_keys($window), ['start', 'end']) !== []
                    || ! is_string($window['start'] ?? null) || ! is_string($window['end'] ?? null)
                    || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $window['start']) !== 1
                    || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $window['end']) !== 1
                    || $window['end'] <= $window['start']
                    || ($previousEnd !== null && $window['start'] < $previousEnd)) {
                    throw new InvalidArgumentException('Support SLA calendar hours are unavailable.');
                }
                $normalized[$weekday][] = ['start' => $window['start'], 'end' => $window['end']];
                $previousEnd = $window['end'];
            }
        }

        $normalizedHolidays = [];
        foreach ($holidays as $holiday) {
            if (! is_string($holiday) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $holiday) !== 1
                || CarbonImmutable::createFromFormat('!Y-m-d', $holiday, self::TIMEZONE)?->format('Y-m-d') !== $holiday
                || isset($normalizedHolidays[$holiday])) {
                throw new InvalidArgumentException('Support SLA calendar holidays are unavailable.');
            }
            $normalizedHolidays[$holiday] = true;
        }

        ksort($normalized, SORT_NUMERIC);
        $normalizedHolidayDates = array_keys($normalizedHolidays);
        sort($normalizedHolidayDates, SORT_STRING);
        $this->weeklyHours = $normalized;
        $this->holidays = $normalizedHolidayDates;
    }

    /** @return list<SupportSlaInterval> */
    public function intervalsBetween(CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($end->lessThanOrEqualTo($start)) {
            throw new InvalidArgumentException('Support SLA interval bounds are unavailable.');
        }
        $period = new SupportSlaInterval($start, $end);
        $firstLocalDate = $start->setTimezone(self::TIMEZONE)->startOfDay();
        $lastLocalDate = $end->setTimezone(self::TIMEZONE)->startOfDay();
        $intervals = [];

        for ($date = $firstLocalDate; $date->lessThanOrEqualTo($lastLocalDate); $date = $date->addDay()) {
            $localDate = $date->format('Y-m-d');
            if (in_array($localDate, $this->holidays, true)) {
                continue;
            }
            foreach ($this->weeklyHours[$date->dayOfWeekIso] ?? [] as $window) {
                $localStart = CarbonImmutable::createFromFormat('!Y-m-d H:i', $localDate.' '.$window['start'], self::TIMEZONE);
                $localEnd = CarbonImmutable::createFromFormat('!Y-m-d H:i', $localDate.' '.$window['end'], self::TIMEZONE);
                if ($localStart === false || $localEnd === false) {
                    throw new InvalidArgumentException('Support SLA calendar hours are unavailable.');
                }
                $intersection = (new SupportSlaInterval($localStart, $localEnd))->intersection($period);
                if ($intersection !== null) {
                    $intervals[] = $intersection;
                }
            }
        }

        return $intervals;
    }

    /** @return array<int,list<array{start:string,end:string}>> */
    public function weeklyHours(): array
    {
        return $this->weeklyHours;
    }

    /** @return list<string> */
    public function holidays(): array
    {
        return $this->holidays;
    }
}
