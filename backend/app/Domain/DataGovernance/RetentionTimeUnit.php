<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Calendar periods remain distinct from fixed elapsed-day durations. */
enum RetentionTimeUnit: string
{
    case ElapsedDays = 'elapsed_days';
    case CalendarMonths = 'calendar_months';
    case CalendarYears = 'calendar_years';
}
