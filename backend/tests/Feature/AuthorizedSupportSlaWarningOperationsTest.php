<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\AuthorizedSupportSlaWarningOperations;
use App\Application\Support\SupportSlaCycleType;
use App\Application\Support\SupportSlaMeasurementLedger;
use App\Application\Support\SupportSlaMeasurementOutcome;
use App\Application\Support\SupportSlaPolicyVersionLedger;
use App\Application\Support\SupportSlaThresholdPolicy;
use App\Application\Support\SupportSlaWarningLedger;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportSlaWarningOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_warning_authority_and_emission_share_a_transaction(): void
    {
        [$actor, $measurement] = $this->measurement();
        $outerLevel = DB::transactionLevel();
        $guard = new class implements AuthorityChangeGuard
        {
            public ?int $transactionLevel = null;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                if ($operation !== 'support_sla_warnings.emit'
                    || ($after['record_type'] ?? null) !== 'support_ticket_sla_warning'
                    || ($after['measurement_id'] ?? null) === null || $actor === null || $reason === '') {
                    throw new InvalidArgumentException('Support SLA warning authority unavailable.');
                }
                $this->transactionLevel = DB::transactionLevel();
            }
        };
        $operations = new AuthorizedSupportSlaWarningOperations(new SupportSlaWarningLedger, $guard);

        $warnings = $operations->emitForMeasurement($measurement, $actor, 'emit SLA warnings');

        self::assertCount(2, $warnings);
        self::assertGreaterThan($outerLevel, $guard->transactionLevel);
        self::assertSame(2, DB::table('support_ticket_sla_warnings')->count());
    }

    public function test_denied_warning_authority_does_not_persist_warnings(): void
    {
        [$actor, $measurement] = $this->measurement();
        $operations = new AuthorizedSupportSlaWarningOperations(
            new SupportSlaWarningLedger,
            new class implements AuthorityChangeGuard
            {
                public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                    array $after, string $reason): void
                {
                    SecurityChangeFence::assertHeld();
                    throw new InvalidArgumentException('Support SLA warning access denied.');
                }
            },
        );

        try {
            $operations->emitForMeasurement($measurement, $actor, 'reject unauthorized warning emission');
            self::fail('Denied warning authority must not persist warnings.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support SLA warning access denied.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('support_ticket_sla_warnings')->count());
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier} */
    private function measurement(): array
    {
        $actor = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $measurement = CanonicalIdentifier::generate();
        $tickets = new SupportTicketLedger;
        $policies = new SupportSlaPolicyVersionLedger;
        $measurements = new SupportSlaMeasurementLedger;

        DB::transaction(function () use ($actor, $ticket, $policy, $measurement, $tickets, $policies, $measurements): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-AUTH-SLA-WARN-001', 'service_request', 'SLA warning ticket', 'Details.',
                'requester-auth-sla-warning', 'account-auth-sla-warning', 'organization-auth-sla-warning',
                'unit-auth-sla-warning', 'provider-auth-sla-warning', 'provider-auth-sla-warning',
                'support-auth-sla-warning-ticket', $actor, 'materialize authorized warning fixture',
            );
            $policies->define(
                $policy, 'policy-auth-sla-warning', 'v1', SupportSlaCycleType::Resolution, 100,
                SupportSlaThresholdPolicy::defaultThresholds(), false,
                CarbonImmutable::parse('2027-01-01T00:00:00Z'), null, $actor,
                'define authorized warning fixture policy',
            );
            $measurements->record(
                $measurement, $ticket, 1, 'cycle-auth-sla-warning', SupportSlaCycleType::Resolution,
                SupportSlaMeasurementOutcome::Unknown, 'policy-auth-sla-warning', 'v1', 'calendar-auth-sla-warning',
                'v1', 'Asia/Kolkata', CarbonImmutable::parse('2027-01-02T12:00:00+05:30'),
                75, 'measurement-auth-sla-warning', $actor, 'record authorized warning fixture measurement',
            );
        });

        return [$actor, $measurement];
    }
}
