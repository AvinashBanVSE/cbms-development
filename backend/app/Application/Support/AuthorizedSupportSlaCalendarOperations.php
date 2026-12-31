<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Applies central authority to immutable Support SLA calendar configuration and effective reads. */
final readonly class AuthorizedSupportSlaCalendarOperations
{
    public function __construct(
        private SupportSlaCalendarVersionLedger $calendars,
        private AuthorityChangeGuard $authority,
    ) {}

    public function define(
        CanonicalIdentifier $versionId,
        SupportSlaCalendarDefinition $calendar,
        CarbonImmutable $effectiveFrom,
        ?CarbonImmutable $effectiveUntil,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use (
            $versionId, $calendar, $effectiveFrom, $effectiveUntil, $actor, $reason,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $this->authority->verify('support_sla_calendars.define', $actor, [], [
                'record_family' => 'support', 'record_type' => 'support_sla_calendar_version',
                'record_id' => $versionId->value, 'calendar_reference' => $calendar->reference,
                'calendar_version' => $calendar->version, 'timezone' => SupportSlaCalendarDefinition::TIMEZONE,
                'weekly_hours' => $calendar->weeklyHours(), 'holidays' => $calendar->holidays(),
                'effective_from' => $effectiveFrom->toIso8601String(),
                'effective_until' => $effectiveUntil?->toIso8601String(),
            ], $reason);

            return $this->calendars->define($versionId, $calendar, $effectiveFrom, $effectiveUntil, $actor, $reason);
        });
    }

    public function effectiveAt(
        string $calendarReference,
        CarbonImmutable $at,
        CanonicalIdentifier $actor,
        string $reason,
    ): SupportSlaCalendarDefinition {
        return DB::transaction(function () use ($calendarReference, $at, $actor, $reason): SupportSlaCalendarDefinition {
            SecurityChangeFence::acquire();
            $calendar = $this->calendars->effectiveAt($calendarReference, $at);
            $this->authority->verify('support_sla_calendars.read', $actor, [
                'record_family' => 'support', 'record_type' => 'support_sla_calendar_version',
                'calendar_reference' => $calendar->reference, 'calendar_version' => $calendar->version,
                'timezone' => SupportSlaCalendarDefinition::TIMEZONE,
            ], [
                'record_family' => 'support', 'record_type' => 'support_sla_calendar_version',
                'calendar_reference' => $calendar->reference, 'calendar_version' => $calendar->version,
                'effective_at' => $at->toIso8601String(),
            ], $reason);

            return $calendar;
        });
    }
}
