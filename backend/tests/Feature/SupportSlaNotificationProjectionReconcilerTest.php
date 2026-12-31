<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\NotificationEventCatalogueStore;
use App\Application\Communication\NotificationEventDefinitionState;
use App\Application\Communication\NotificationEventOccurrenceStore;
use App\Application\Communication\SupportNotificationEventOccurrenceProjector;
use App\Application\Communication\SupportSlaNotificationProjectionReconciler;
use App\Application\Support\SupportNotificationEventCatalog;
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

final class SupportSlaNotificationProjectionReconcilerTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function test_reconciliation_rejects_unbounded_batch_requests(): void
    {
        $reconciler = new SupportSlaNotificationProjectionReconciler(
            new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
        );
        $this->expectExceptionMessage('Support SLA warning reconciliation request is unavailable.');
        $reconciler->reconcileWarnings(CanonicalIdentifier::generate(), 'invalid reconciliation', 501);
    }

    public function test_warning_reconciliation_rejects_control_characters_in_reason(): void
    {
        $reconciler = new SupportSlaNotificationProjectionReconciler(
            new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
        );

        foreach (["line\nbreak", "line\rbreak", "nul\0byte"] as $reason) {
            try {
                $reconciler->reconcileWarnings(CanonicalIdentifier::generate(), $reason);
                self::fail('A control character was accepted in the warning reconciliation reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support SLA warning reconciliation request is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_breach_reconciliation_rejects_control_characters_in_reason(): void
    {
        $reconciler = new SupportSlaNotificationProjectionReconciler(
            new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
        );

        foreach (["line\nbreak", "line\rbreak", "nul\0byte"] as $reason) {
            try {
                $reconciler->reconcileBreaches(CanonicalIdentifier::generate(), $reason);
                self::fail('A control character was accepted in the breach reconciliation reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support SLA breach reconciliation request is unavailable.', $exception->getMessage());
            }
        }
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_sla_warning_projects_idempotently_without_becoming_a_breach(): void
    {
        $actor = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $measurement = CanonicalIdentifier::generate();
        $tickets = new SupportTicketLedger;
        $catalogue = new NotificationEventCatalogueStore($this);
        $definition = SupportNotificationEventCatalog::definitions()['support.ticket.sla_warning'];
        $event = $catalogue->register(
            'support.ticket.sla_warning', $definition['friendly_name'], $definition['description'],
            $definition['contract'], $actor, 'register SLA warning event',
        );
        $catalogue->transition($event, 1, NotificationEventDefinitionState::Active,
            ['review' => 'SLA warning event contract reviewed'], $actor, 'activate SLA warning event');

        DB::transaction(function () use ($tickets, $ticket, $actor, $policy, $measurement): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-SLA-WARN-EVENT-001', 'service_request', 'SLA warning event ticket', 'Details.',
                'requester-sla-warning-event', 'account-sla-warning-event', 'organization-sla-warning-event',
                'unit-sla-warning-event', 'provider-sla-warning-event', 'provider-sla-warning-event',
                'support-sla-warning-event-ticket', $actor, 'materialize SLA warning event ticket',
            );
            (new SupportSlaPolicyVersionLedger)->define(
                $policy, 'policy-sla-warning-event', 'v1', SupportSlaCycleType::Resolution, 100,
                SupportSlaThresholdPolicy::defaultThresholds(), false,
                CarbonImmutable::parse('2027-01-01 00:00:00 UTC'), null, $actor,
                'define SLA warning event policy',
            );
            (new SupportSlaMeasurementLedger)->record(
                $measurement, $ticket, 1, 'cycle-sla-warning-event', SupportSlaCycleType::Resolution,
                SupportSlaMeasurementOutcome::Met, 'policy-sla-warning-event', 'v1', 'calendar-sla-warning-event',
                'v1', 'Asia/Kolkata', CarbonImmutable::parse('2027-01-02 12:00:00 Asia/Kolkata'),
                75, 'measurement-sla-warning-event', $actor, 'record SLA warning event measurement',
            );
            (new SupportSlaWarningLedger)->emitForMeasurement($measurement, $actor, 'emit SLA warning event');
        });

        $warningValue = DB::table('support_ticket_sla_warnings')->value('id');
        if (! is_string($warningValue)) {
            throw new InvalidArgumentException('SLA warning identity evidence is unavailable.');
        }
        $warning = CanonicalIdentifier::fromString($warningValue);
        $reconciler = new SupportSlaNotificationProjectionReconciler(
            new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
        );
        $batch = $reconciler->reconcileWarnings($actor, 'reconcile SLA warning event', 1);
        self::assertSame([$warning->value], array_map(
            static fn (CanonicalIdentifier $id): string => $id->value,
            $batch->projected,
        ));
        self::assertSame([], $batch->deferred);

        $replayedBatch = $reconciler->reconcileWarnings($actor, 'replay SLA warning reconciliation', 1);
        self::assertSame([], $replayedBatch->projected);
        self::assertSame([], $replayedBatch->deferred);

        self::assertSame(1, DB::table('communication_event_occurrences')->count());
        $payloadValue = DB::table('communication_event_occurrences')->value('payload');
        if (! is_string($payloadValue)) {
            throw new InvalidArgumentException('Communication occurrence payload is unavailable.');
        }
        $payload = json_decode($payloadValue, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload)) {
            throw new InvalidArgumentException('Communication occurrence payload shape is unavailable.');
        }
        self::assertSame('TKT-SLA-WARN-EVENT-001', $payload['ticket_reference'] ?? null);
        self::assertSame('resolution', $payload['sla_metric'] ?? null);
        self::assertSame('0.5000', $payload['threshold'] ?? null);
    }

    public function test_sla_breach_reconciliation_projects_only_breached_measurements_once(): void
    {
        $actor = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $measurement = CanonicalIdentifier::generate();
        $catalogue = new NotificationEventCatalogueStore($this);
        $definition = SupportNotificationEventCatalog::definitions()['support.ticket.sla_breach'];
        $event = $catalogue->register(
            'support.ticket.sla_breach', $definition['friendly_name'], $definition['description'],
            $definition['contract'], $actor, 'register SLA breach event',
        );
        $catalogue->transition($event, 1, NotificationEventDefinitionState::Active,
            ['review' => 'SLA breach event contract reviewed'], $actor, 'activate SLA breach event');

        DB::transaction(function () use ($ticket, $actor, $policy, $measurement): void {
            (new SupportTicketLedger)->materializeSubmitted(
                $ticket, 'TKT-SLA-BREACH-EVENT-001', 'service_request', 'SLA breach event ticket', 'Details.',
                'requester-sla-breach-event', 'account-sla-breach-event', 'organization-sla-breach-event',
                'unit-sla-breach-event', 'provider-sla-breach-event', 'provider-sla-breach-event',
                'support-sla-breach-event-ticket', $actor, 'materialize SLA breach event ticket',
            );
            (new SupportSlaPolicyVersionLedger)->define(
                $policy, 'policy-sla-breach-event', 'v1', SupportSlaCycleType::Resolution, 100,
                SupportSlaThresholdPolicy::defaultThresholds(), false,
                CarbonImmutable::parse('2027-01-01 00:00:00 UTC'), null, $actor,
                'define SLA breach event policy',
            );
            (new SupportSlaMeasurementLedger)->record(
                $measurement, $ticket, 1, 'cycle-sla-breach-event', SupportSlaCycleType::Resolution,
                SupportSlaMeasurementOutcome::Breached, 'policy-sla-breach-event', 'v1', 'calendar-sla-breach-event',
                'v1', 'Asia/Kolkata', CarbonImmutable::parse('2027-01-02 12:00:00 Asia/Kolkata'),
                101, 'measurement-sla-breach-event', $actor, 'record SLA breach event measurement',
            );
        });

        $reconciler = new SupportSlaNotificationProjectionReconciler(
            new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
        );
        $batch = $reconciler->reconcileBreaches($actor, 'reconcile SLA breach event', 1);
        self::assertSame([$measurement->value], array_map(
            static fn (CanonicalIdentifier $id): string => $id->value,
            $batch->projected,
        ));
        self::assertSame([], $batch->deferred);

        $replayedBatch = $reconciler->reconcileBreaches($actor, 'replay SLA breach reconciliation', 1);
        self::assertSame([], $replayedBatch->projected);
        self::assertSame([], $replayedBatch->deferred);
        self::assertSame(1, DB::table('communication_event_occurrences')->count());
        self::assertSame('support.ticket.sla_breach', DB::table('communication_event_occurrences')->value('code'));
    }
}
