<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\AuthorizedSupportSlaMeasurementOperations;
use App\Application\Support\SupportSlaCycleType;
use App\Application\Support\SupportSlaCalendarDefinition;
use App\Application\Support\SupportSlaInterval;
use App\Application\Support\SupportSlaIntervalEvidence;
use App\Application\Support\SupportSlaMeasurementLedger;
use App\Application\Support\SupportSlaMeasurementOutcome;
use App\Application\Support\SupportSlaThresholdPolicy;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportSlaMeasurementOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_interval_path_rejects_a_breach_at_the_exact_policy_target(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void {}
        };
        $tickets = new SupportTicketLedger;
        $operations = new AuthorizedSupportSlaMeasurementOperations(new SupportSlaMeasurementLedger, $tickets, $guard);
        $ticket = CanonicalIdentifier::generate();
        $measurement = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Support SLA measurement outcome conflicts with policy target.');

        DB::transaction(function () use ($tickets, $operations, $ticket, $measurement, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000063', 'question', 'Exact target SLA ticket', 'Details.',
                'requester-63', 'account-63', 'organization-63', 'unit-63', 'provider-63', 'provider-63',
                'support-ticket-key-63', $actor, 'materialize exact target SLA ticket',
            );
            $operations->recordFromIntervals(
                $measurement, $ticket, 1, 'cycle-63',
                new SupportSlaThresholdPolicy(SupportSlaCycleType::Resolution, 7200, [], false),
                'policy-63', 'v1', 'calendar-63', 'v1', 'Asia/Kolkata',
                CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 11:00:00 Asia/Kolkata'),
                [new SupportSlaInterval(
                    CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                    CarbonImmutable::parse('2027-01-04 11:00:00 Asia/Kolkata'),
                )], [], SupportSlaMeasurementOutcome::Breached, 'support-sla-key-63', $actor,
                'reject breach at exact target',
            );
        });
    }

    public function test_measurement_requires_central_authority_and_exact_binding(): void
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
                if (($after['record_family'] ?? null) !== 'support'
                    || ($after['record_type'] ?? null) !== 'support_ticket_sla_measurement'
                    || ($after['ticket_id'] ?? null) === null
                    || ($after['policy_version'] ?? null) === null
                    || ($after['elapsed_seconds'] ?? null) !== 3600) {
                    throw new InvalidArgumentException('Support SLA measurement binding unavailable.');
                }
            }
        };
        $tickets = new SupportTicketLedger;
        $operations = new AuthorizedSupportSlaMeasurementOperations(new SupportSlaMeasurementLedger, $tickets, $guard);
        $ticket = CanonicalIdentifier::generate();
        $measurement = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $operations, $ticket, $measurement, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000062', 'question', 'Authorized SLA ticket', 'Details.',
                'requester-62', 'account-62', 'organization-62', 'unit-62', 'provider-62', 'provider-62',
                'support-ticket-key-62', $actor, 'materialize authorized SLA ticket',
            );
            $operations->recordFromIntervals(
                $measurement, $ticket, 1, 'cycle-62',
                new SupportSlaThresholdPolicy(SupportSlaCycleType::Assignment, 7200, [], false),
                'policy-62', 'v1', 'calendar-62', 'v1', 'Asia/Kolkata',
                CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 10:00:00 Asia/Kolkata'),
                [new SupportSlaInterval(
                    CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                    CarbonImmutable::parse('2027-01-04 11:00:00 Asia/Kolkata'),
                )], [], SupportSlaMeasurementOutcome::Unknown, 'support-sla-key-62', $actor,
                'record unresolved assignment timing',
            );
        });

        $evidence = DB::table('support_ticket_sla_measurement_interval_evidence')
            ->where('measurement_id', $measurement->value)->first();
        self::assertNotNull($evidence);
        $snapshot = json_decode($evidence->interval_snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('2027-01-04T03:30:00.000000Z', $snapshot['countable'][0]['start_at']);
        self::assertSame('2027-01-04T04:30:00.000000Z', $snapshot['countable'][0]['end_at']);
        self::assertSame([], $snapshot['customer_wait']);
        (new SupportSlaMeasurementLedger)->recordIntervalEvidence($measurement, new SupportSlaIntervalEvidence([
            new SupportSlaInterval(
                CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-04 10:00:00 Asia/Kolkata'),
            ),
        ], []));
        self::assertSame(1, DB::table('support_ticket_sla_measurement_interval_evidence')
            ->where('measurement_id', $measurement->value)->count());
        self::assertSame(['support_sla_measurements.record'], $guard->operations);
        self::assertSame([4], $guard->transactionLevels);
    }

    public function test_calendar_measurement_persists_the_exact_calendar_version_and_intervals(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                if (($after['calendar_reference'] ?? null) !== 'calendar-synthetic'
                    || ($after['calendar_version'] ?? null) !== 'v3'
                    || ($after['elapsed_seconds'] ?? null) !== 7200) {
                    throw new InvalidArgumentException('Support SLA calendar measurement binding unavailable.');
                }
            }
        };
        $ticket = CanonicalIdentifier::generate();
        $measurement = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $operations = new AuthorizedSupportSlaMeasurementOperations(
            new SupportSlaMeasurementLedger, new SupportTicketLedger, $guard,
        );
        $calendar = new SupportSlaCalendarDefinition('calendar-synthetic', 'v3', [
            2 => [['start' => '09:00', 'end' => '17:00']],
        ], ['2027-01-04']);

        DB::transaction(function () use ($ticket, $measurement, $actor, $operations, $calendar): void {
            (new SupportTicketLedger)->materializeSubmitted(
                $ticket, 'TKT-000064', 'question', 'Calendar SLA ticket', 'Details.',
                'requester-64', 'account-64', 'organization-64', 'unit-64', 'provider-64', 'provider-64',
                'support-ticket-key-64', $actor, 'materialize calendar SLA ticket',
            );
            $operations->recordFromCalendar(
                $measurement, $ticket, 1, 'resolution-cycle-64',
                new SupportSlaThresholdPolicy(SupportSlaCycleType::Resolution, 7200, [], false),
                'policy-64', 'v2', $calendar, 'Asia/Kolkata',
                CarbonImmutable::parse('2027-01-04 09:00:00 Asia/Kolkata'),
                CarbonImmutable::parse('2027-01-05 11:00:00 Asia/Kolkata'), [],
                SupportSlaMeasurementOutcome::Met, 'support-sla-key-64', $actor,
                'record exact calendar SLA interval',
            );
        });

        $row = DB::table('support_ticket_sla_measurements')->where('id', $measurement->value)->first();
        self::assertSame('policy-64', $row->policy_reference);
        self::assertSame('v2', $row->policy_version);
        self::assertSame('calendar-synthetic', $row->calendar_reference);
        self::assertSame('v3', $row->calendar_version);
        self::assertSame(7200, (int) $row->elapsed_seconds);
        self::assertSame(64, strlen(DB::table('support_ticket_sla_measurement_interval_evidence')
            ->where('measurement_id', $measurement->value)->value('interval_digest')));
    }
}
