<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\AuthorizedSupportSlaCalendarOperations;
use App\Application\Support\SupportSlaCalendarDefinition;
use App\Application\Support\SupportSlaCalendarVersionLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportSlaCalendarOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_calendar_versions_are_authorized_immutable_and_effective_dated(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            /** @var list<string> */
            public array $operations = [];

            /** @var list<int> */
            public array $transactionLevels = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->operations[] = $operation;
                $this->transactionLevels[] = DB::transactionLevel();
                if (($after['record_type'] ?? null) !== 'support_sla_calendar_version'
                    || ($after['timezone'] ?? SupportSlaCalendarDefinition::TIMEZONE) !== SupportSlaCalendarDefinition::TIMEZONE) {
                    throw new InvalidArgumentException('Support SLA calendar binding unavailable.');
                }
            }
        };
        $operations = new AuthorizedSupportSlaCalendarOperations(new SupportSlaCalendarVersionLedger, $guard);
        $actor = CanonicalIdentifier::generate();
        $versionId = CanonicalIdentifier::generate();
        $calendar = new SupportSlaCalendarDefinition('calendar-synthetic', 'v1', [
            1 => [['start' => '09:00', 'end' => '17:00']],
        ], ['2027-01-04']);

        DB::transaction(function () use ($operations, $actor, $versionId, $calendar): void {
            $first = $operations->define(
                $versionId, $calendar,
                CarbonImmutable::parse('2027-01-01 00:00:00 UTC'),
                CarbonImmutable::parse('2027-02-01 00:00:00 UTC'),
                $actor, 'define synthetic support calendar',
            );
            $replayed = $operations->define(
                $versionId, $calendar,
                CarbonImmutable::parse('2027-01-01 00:00:00 UTC'),
                CarbonImmutable::parse('2027-02-01 00:00:00 UTC'),
                $actor, 'replay synthetic support calendar',
            );
            self::assertSame($first->value, $replayed->value);
            $effective = $operations->effectiveAt(
                'calendar-synthetic', CarbonImmutable::parse('2027-01-15 12:00:00 UTC'),
                $actor, 'read effective support calendar',
            );
            self::assertSame('v1', $effective->version);
            self::assertSame(['2027-01-04'], $effective->holidays());
        });

        self::assertSame([
            'support_sla_calendars.define', 'support_sla_calendars.define', 'support_sla_calendars.read',
        ], $guard->operations);
        self::assertSame([3, 3, 3], $guard->transactionLevels);
        self::assertSame(1, DB::table('support_sla_calendar_versions')
            ->where('calendar_reference', 'calendar-synthetic')->count());
    }

    public function test_calendar_versions_reject_overlapping_effective_windows(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
            }
        };
        $operations = new AuthorizedSupportSlaCalendarOperations(new SupportSlaCalendarVersionLedger, $guard);
        $actor = CanonicalIdentifier::generate();
        $first = new SupportSlaCalendarDefinition('calendar-overlap', 'v1', [1 => [['start' => '09:00', 'end' => '17:00']]]);
        $second = new SupportSlaCalendarDefinition('calendar-overlap', 'v2', [1 => [['start' => '10:00', 'end' => '16:00']]]);
        $operations->define(
            CanonicalIdentifier::generate(), $first,
            CarbonImmutable::parse('2027-01-01 00:00:00 UTC'),
            CarbonImmutable::parse('2027-02-01 00:00:00 UTC'), $actor, 'define first synthetic calendar',
        );

        $this->expectExceptionMessage('effective windows overlap');
        $operations->define(
            CanonicalIdentifier::generate(), $second,
            CarbonImmutable::parse('2027-01-15 00:00:00 UTC'), null, $actor,
            'reject overlapping synthetic calendar',
        );
    }
}
