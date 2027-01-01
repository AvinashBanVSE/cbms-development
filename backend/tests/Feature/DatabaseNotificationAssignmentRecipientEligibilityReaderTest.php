<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationAssignmentRecipientEligibilityReader;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Application\Support\SupportResponsibilityLedger;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DatabaseNotificationAssignmentRecipientEligibilityReaderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_exact_current_agent_assignment_produces_a_ticket_bound_candidate(): void
    {
        [$ticket, $assignment, $agent, $provider] = $this->assignedTicket(true);
        $accounts = new class($agent->value, $provider->value) implements NotificationSpecificUserEligibilityReader
        {
            public function __construct(private readonly string $agent, private readonly string $provider) {}

            public function eligibleCandidate(string $accountReference, string $context, string $contextReference,
                string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                if ($accountReference !== $this->agent || $context !== 'provider'
                    || $contextReference !== $this->provider || $purpose !== 'support.communication'
                    || $eventTimeBasis !== 'current_authorized') {
                    return null;
                }

                return new NotificationRecipientCandidate($this->agent, $context, $this->provider, 'account:eligible');
            }
        };
        $reader = new DatabaseNotificationAssignmentRecipientEligibilityReader($accounts);

        $evidence = $reader->currentEligibleAssignees(
            'ASN-000081', 1, 'support.ticket', $ticket->value, 'support.communication', 'current_authorized', null,
        );
        $eventTime = $reader->currentEligibleAssignees(
            'ASN-000081', 1, 'support.ticket', $ticket->value, 'support.communication', 'event',
            CarbonImmutable::now('UTC'),
        );
        $beforeAssignment = $reader->currentEligibleAssignees(
            'ASN-000081', 1, 'support.ticket', $ticket->value, 'support.communication', 'event',
            CarbonImmutable::now('UTC')->subHour(),
        );

        self::assertCount(1, $evidence);
        self::assertCount(1, $eventTime);
        self::assertSame([], $beforeAssignment);
        self::assertSame('ASN-000081', $evidence[0]->assignmentReference);
        self::assertSame(1, $evidence[0]->assignmentVersion);
        self::assertSame($agent->value, $evidence[0]->candidate->reference);
        self::assertSame('support.ticket', $evidence[0]->candidate->context);
        self::assertSame($ticket->value, $evidence[0]->candidate->contextReference);
    }

    public function test_queue_only_stale_and_foreign_assignments_do_not_select_an_agent(): void
    {
        [$ticket, , , $provider] = $this->assignedTicket(false);
        $accounts = new class implements NotificationSpecificUserEligibilityReader
        {
            public function eligibleCandidate(string $accountReference, string $context, string $contextReference,
                string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return new NotificationRecipientCandidate($accountReference, $context, $contextReference, 'account:eligible');
            }
        };
        $reader = new DatabaseNotificationAssignmentRecipientEligibilityReader($accounts);

        self::assertSame([], $reader->currentEligibleAssignees(
            'ASN-000082', 1, 'support.ticket', $ticket->value, 'support.communication', 'current_authorized', null,
        ));
        self::assertSame([], $reader->currentEligibleAssignees(
            'ASN-000082', 2, 'support.ticket', $ticket->value, 'support.communication', 'current_authorized', null,
        ));
        self::assertSame([], $reader->currentEligibleAssignees(
            'ASN-000082', 1, 'support.ticket', CanonicalIdentifier::generate()->value,
            'support.communication', 'current_authorized', null,
        ));
        self::assertSame([], $reader->currentEligibleAssignees(
            'ASN-000082', 1, 'organization', $provider->value,
            'support.communication', 'current_authorized', null,
        ));
    }

    public function test_event_time_basis_uses_assignment_interval_while_current_basis_uses_active_assignment(): void
    {
        [$ticket, , $agent, $provider] = $this->assignedTicket(true);
        $assignmentStartedAt = CarbonImmutable::parse(DB::table('support_ticket_responsibilities')
            ->where('assignment_reference', 'ASN-000081')->value('started_at'));
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ticket, $agent, $actor): void {
            (new SupportResponsibilityLedger)->assign(
                CanonicalIdentifier::generate(), $ticket, 1, 'ASN-000083', 'fixture-desk',
                'replacement-queue', $agent->value, 'assignment-eligibility.fixture', 'notification-assignment-key-83',
                $actor, 'reassign isolated responsibility fixture',
            );
        });
        $accounts = new class($agent->value, $provider->value) implements NotificationSpecificUserEligibilityReader
        {
            public function __construct(private readonly string $agent, private readonly string $provider) {}

            public function eligibleCandidate(string $accountReference, string $context, string $contextReference,
                string $purpose, string $eventTimeBasis, ?CarbonImmutable $occurredAt): ?NotificationRecipientCandidate
            {
                return $accountReference === $this->agent && $context === 'provider'
                    && $contextReference === $this->provider
                    ? new NotificationRecipientCandidate($this->agent, $context, $this->provider, 'account:eligible')
                    : null;
            }
        };
        $reader = new DatabaseNotificationAssignmentRecipientEligibilityReader($accounts);
        $eventAt = $assignmentStartedAt->addMicrosecond();

        self::assertSame([], $reader->currentEligibleAssignees(
            'ASN-000081', 1, 'support.ticket', $ticket->value,
            'support.communication', 'current_authorized', null,
        ));
        $eventEvidence = $reader->currentEligibleAssignees(
            'ASN-000081', 1, 'support.ticket', $ticket->value,
            'support.communication', 'event', $eventAt,
        );
        $endedAssignment = DB::table('support_ticket_responsibilities')
            ->where('assignment_reference', 'ASN-000081')->first();
        self::assertCount(1, $eventEvidence);
        self::assertSame('notification-assignment.sha256:'.hash('sha256', implode("\0", [
            $endedAssignment->id, 'ASN-000081', '1', $ticket->value,
            $endedAssignment->started_at, $endedAssignment->ended_at, 'event',
            $eventAt->utc()->format('Y-m-d\\TH:i:s.uP'), $agent->value, $provider->value, 'account:eligible',
        ])), $eventEvidence[0]->eligibilityEvidenceReference);
        self::assertSame([], $reader->currentEligibleAssignees(
            'ASN-000081', 1, 'support.ticket', $ticket->value,
            'support.communication', 'event', CarbonImmutable::now('UTC')->addSecond(),
        ));
        self::assertSame([], $reader->currentEligibleAssignees(
            'ASN-000081', 1, 'support.ticket', $ticket->value,
            'support.communication', 'event', $assignmentStartedAt->subMicrosecond(),
        ));
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,CanonicalIdentifier,CanonicalIdentifier} */
    private function assignedTicket(bool $withAgent): array
    {
        $ticket = CanonicalIdentifier::generate();
        $assignment = CanonicalIdentifier::generate();
        $agent = CanonicalIdentifier::generate();
        $provider = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ticket, $assignment, $agent, $provider, $actor, $withAgent): void {
            (new SupportTicketLedger)->materializeSubmitted(
                $ticket, 'TKT-000081', 'question', 'Assignment eligibility fixture', 'Synthetic details.',
                'fixture-requester', 'fixture-account-context', 'fixture-scope', 'fixture-entity',
                $provider->value, $provider->value, 'notification-assignment-ticket-81', $actor,
                'create isolated assignment eligibility fixture',
            );
            (new SupportResponsibilityLedger)->assign(
                $assignment, $ticket, 1, $withAgent ? 'ASN-000081' : 'ASN-000082',
                'fixture-desk', 'fixture-queue', $withAgent ? $agent->value : null,
                'assignment-eligibility.fixture',
                $withAgent ? 'notification-assignment-key-81' : 'notification-assignment-key-82',
                $actor, 'create isolated responsibility fixture',
            );
        });

        return [$ticket, $assignment, $agent, $provider];
    }
}
