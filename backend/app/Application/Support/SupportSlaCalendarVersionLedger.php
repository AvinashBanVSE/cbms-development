<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists immutable, effective-dated Support business calendar versions. */
final readonly class SupportSlaCalendarVersionLedger
{
    public function define(
        CanonicalIdentifier $versionId,
        SupportSlaCalendarDefinition $calendar,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        if ($effectiveUntil !== null && $effectiveUntil->lessThanOrEqualTo($effectiveFrom)) {
            throw new InvalidArgumentException('Support SLA calendar effective window is unavailable.');
        }
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason)) {
            throw new InvalidArgumentException('Support SLA calendar operation reason is invalid.');
        }
        try {
            $weeklyHours = $calendar->weeklyHours() === []
                ? '{}'
                : json_encode($calendar->weeklyHours(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
            $holidays = json_encode($calendar->holidays(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Support SLA calendar definition is unavailable.', previous: $exception);
        }

        return DB::transaction(function () use (
            $versionId, $calendar, $weeklyHours, $holidays, $effectiveFrom, $effectiveUntil, $actor, $reason,
        ): CanonicalIdentifier {
            // Serialize all identity and effective-window decisions for one calendar
            // before reading the version row. Under READ COMMITTED, a waiter then
            // observes a concurrently committed identical version and can replay it.
            DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                'support-sla-calendar:'.$calendar->reference,
            ]);
            $existing = DB::table('support_sla_calendar_versions')->where('calendar_reference', $calendar->reference)
                ->where('calendar_version', $calendar->version)->lockForUpdate()->first();
            if ($existing !== null) {
                try {
                    $existingWeeklyHours = json_decode(DatabaseRow::string($existing, 'weekly_hours'), true, 512, JSON_THROW_ON_ERROR);
                    $existingHolidays = json_decode(DatabaseRow::string($existing, 'holidays'), true, 512, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new InvalidArgumentException('Stored Support SLA calendar is unavailable.', previous: $exception);
                }
                if (DatabaseRow::string($existing, 'id') !== $versionId->value
                    || $existingWeeklyHours != $calendar->weeklyHours()
                    || $existingHolidays != $calendar->holidays()
                    || DatabaseRow::string($existing, 'timezone') !== SupportSlaCalendarDefinition::TIMEZONE
                    || ! DatabaseRow::sameTimestamp(DatabaseRow::string($existing, 'effective_from'), $effectiveFrom)
                    || ! $this->sameNullableTimestamp(DatabaseRow::nullableString($existing, 'effective_until'), $effectiveUntil)) {
                    throw new InvalidArgumentException('Support SLA calendar version identity conflicts.');
                }

                return $versionId;
            }
            if (DB::table('support_sla_calendar_versions')->where('id', $versionId->value)->exists()) {
                throw new InvalidArgumentException('Support SLA calendar version identity already exists.');
            }
            $this->assertNoEffectiveWindowOverlap($calendar->reference, $effectiveFrom, $effectiveUntil);
            DB::table('support_sla_calendar_versions')->insert([
                'id' => $versionId->value, 'calendar_reference' => $calendar->reference,
                'calendar_version' => $calendar->version, 'timezone' => SupportSlaCalendarDefinition::TIMEZONE,
                'weekly_hours' => $weeklyHours, 'holidays' => $holidays,
                'effective_from' => $effectiveFrom, 'effective_until' => $effectiveUntil,
                'actor_reference' => $actor->value, 'reason' => $reason, 'created_at' => now(),
            ]);

            return $versionId;
        }, 3);
    }

    public function effectiveAt(string $calendarReference, CarbonImmutable $at): SupportSlaCalendarDefinition
    {
        if ($calendarReference === '' || trim($calendarReference) !== $calendarReference
            || mb_strlen($calendarReference) > 150) {
            throw new InvalidArgumentException('Support SLA calendar reference is unavailable.');
        }
        $rows = DB::table('support_sla_calendar_versions')->where('calendar_reference', $calendarReference)
            ->where('effective_from', '<=', $at)->where(function ($query) use ($at): void {
                $query->whereNull('effective_until')->orWhere('effective_until', '>', $at);
            })->orderBy('calendar_version')->get();
        if ($rows->count() !== 1) {
            throw new InvalidArgumentException('Effective Support SLA calendar version is unavailable.');
        }
        $row = $rows->first();
        if (! is_object($row) || DatabaseRow::string($row, 'timezone') !== SupportSlaCalendarDefinition::TIMEZONE) {
            throw new InvalidArgumentException('Effective Support SLA calendar version is unavailable.');
        }

        return $this->definitionFromRow($row);
    }

    /** Resolve the immutable version pinned in accepted commercial terms, including after later versions activate. */
    public function exactVersion(string $calendarReference, string $calendarVersion): SupportSlaCalendarDefinition
    {
        if ($calendarReference === '' || trim($calendarReference) !== $calendarReference
            || mb_strlen($calendarReference) > 150 || $calendarVersion === ''
            || trim($calendarVersion) !== $calendarVersion || mb_strlen($calendarVersion) > 80) {
            throw new InvalidArgumentException('Support SLA calendar version is unavailable.');
        }
        $row = DB::table('support_sla_calendar_versions')->where('calendar_reference', $calendarReference)
            ->where('calendar_version', $calendarVersion)->first();
        if ($row === null || DatabaseRow::string($row, 'timezone') !== SupportSlaCalendarDefinition::TIMEZONE) {
            throw new InvalidArgumentException('Support SLA calendar version is unavailable.');
        }

        return $this->definitionFromRow($row);
    }

    private function definitionFromRow(object $row): SupportSlaCalendarDefinition
    {
        try {
            $weeklyHours = json_decode(DatabaseRow::string($row, 'weekly_hours'), true, 512, JSON_THROW_ON_ERROR);
            $holidays = json_decode(DatabaseRow::string($row, 'holidays'), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Stored Support SLA calendar is unavailable.', previous: $exception);
        }
        if (! is_array($weeklyHours) || ($weeklyHours !== [] && array_is_list($weeklyHours))
            || ! is_array($holidays) || ! array_is_list($holidays)) {
            throw new InvalidArgumentException('Stored Support SLA calendar is unavailable.');
        }

        return new SupportSlaCalendarDefinition(
            DatabaseRow::string($row, 'calendar_reference'), DatabaseRow::string($row, 'calendar_version'),
            $weeklyHours, $holidays,
        );
    }

    private function assertNoEffectiveWindowOverlap(
        string $calendarReference,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
    ): void {
        $versions = DB::table('support_sla_calendar_versions')->where('calendar_reference', $calendarReference)
            ->lockForUpdate()->get(['effective_from', 'effective_until']);
        foreach ($versions as $version) {
            if (! is_string($version->effective_from ?? null)
                || ($version->effective_until !== null && ! is_string($version->effective_until))) {
                throw new InvalidArgumentException('Support SLA calendar effective window is unavailable.');
            }
            $existingFrom = CarbonImmutable::parse($version->effective_from);
            $existingUntil = $version->effective_until === null ? null : CarbonImmutable::parse($version->effective_until);
            if (($existingUntil === null || $effectiveFrom->lessThan($existingUntil))
                && ($effectiveUntil === null || $existingFrom->lessThan($effectiveUntil))) {
                throw new InvalidArgumentException('Support SLA calendar effective windows overlap.');
            }
        }
    }

    private function sameNullableTimestamp(?string $existing, ?CarbonImmutable $requested): bool
    {
        if ($existing === null || $requested === null) {
            return $existing === null && $requested === null;
        }

        return DatabaseRow::sameTimestamp($existing, $requested);
    }
}
