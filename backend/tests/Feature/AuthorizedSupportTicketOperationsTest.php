<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Support\AuthorizedSupportTicketOperations;
use App\Application\Support\SupportNotificationExecutionContracts;
use App\Application\Support\SupportResponsibilityLedger;
use App\Application\Support\SupportSlaCycleType;
use App\Application\Support\SupportSlaMeasurementLedger;
use App\Application\Support\SupportSlaMeasurementOutcome;
use App\Application\Support\SupportTicketLedger;
use App\Application\Support\SupportTicketRoutingEvidence;
use App\Application\Support\SupportTicketRoutingResolver;
use App\Application\Support\SupportTicketContext;
use App\Application\Support\SupportTicketImpact;
use App\Application\Support\SupportTicketPriority;
use App\Application\Support\SupportTicketState;
use App\Application\Support\SupportTicketTriageAssessment;
use App\Application\Support\SupportTicketUrgency;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportTicketOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_provider_own_ticket_preserves_origin_and_routes_to_main_portal_without_relationship_generation(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public array $after = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                if ($operation === 'support_tickets.create') {
                    $this->after = $after;
                }
            }
        };
        $originProvider = 'provider-origin';
        $mainPortal = 'main-portal-provider-desk';
        $operations = $this->operations($guard,
            new SyntheticSupportTicketRoutingResolver($mainPortal, $originProvider, null, SupportTicketContext::Provider));
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        $operations->create(
            $ticket, 'TKT-000030', 'service_request', 'Provider service request', 'Request review of a provider issue.',
            'provider-requester', $originProvider, $originProvider, $originProvider,
            $originProvider, $mainPortal, 'provider-own-ticket-30', $actor, 'route provider-owned ticket',
        );

        self::assertSame($originProvider, DB::table('support_tickets')->where('id', $ticket->value)
            ->value('original_provider_reference'));
        self::assertSame($mainPortal, DB::table('support_tickets')->where('id', $ticket->value)
            ->value('current_provider_reference'));
        self::assertSame('provider', DB::table('support_tickets')->where('id', $ticket->value)
            ->value('support_context_kind'));
        self::assertNull(DB::table('support_tickets')->where('id', $ticket->value)
            ->value('provider_relationship_version'));
        $history = json_decode((string) DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
            ->where('revision', 1)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('provider', $history['support_context_kind']);
        self::assertSame($originProvider, $guard->after['original_provider_reference']);
        self::assertSame($mainPortal, $guard->after['current_provider_reference']);
        self::assertSame('provider', $guard->after['support_context_kind']);
        self::assertNull($guard->after['provider_relationship_version']);
    }

    public function test_support_triage_uses_the_normative_matrix_and_persists_authorized_history(): void
    {
        $expected = [
            'high' => ['high' => 'p1', 'medium' => 'p2', 'low' => 'p3'],
            'medium' => ['high' => 'p2', 'medium' => 'p3', 'low' => 'p4'],
            'low' => ['high' => 'p3', 'medium' => 'p4', 'low' => 'p4'],
        ];
        foreach (SupportTicketImpact::cases() as $impact) {
            foreach (SupportTicketUrgency::cases() as $urgency) {
                self::assertSame($expected[$impact->value][$urgency->value],
                    SupportTicketTriageAssessment::fromReported($impact, $urgency)->priority->value);
            }
        }

        $guard = new class implements AuthorityChangeGuard
        {
            /** @var list<array{operation:string,before:array<string,mixed>,after:array<string,mixed>}> */
            public array $calls = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->calls[] = compact('operation', 'before', 'after');
            }
        };
        $operations = $this->operations($guard);
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $operations->create(
            $ticket, 'TKT-000031', 'incident', 'Service interruption', 'The service is unavailable.',
            'requester-31', 'account-31', 'organization-31', 'service-31', 'provider-31', 'provider-31',
            'support-ticket-key-31', $actor, 'materialize triage ticket',
            SupportTicketImpact::High, SupportTicketUrgency::Low,
        );
        self::assertSame('p3', DB::table('support_tickets')->where('id', $ticket->value)->value('priority'));
        self::assertSame(4, (int) DB::table('support_tickets')->where('id', $ticket->value)
            ->value('provider_relationship_version'));
        self::assertSame('support-requester-eligibility.fixture', DB::table('support_tickets')
            ->where('id', $ticket->value)->value('requester_eligibility_evidence_reference'));
        $submitted = json_decode((string) DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
            ->where('revision', 1)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(4, $submitted['provider_relationship_version']);
        self::assertSame('support-requester-eligibility.fixture', $submitted['requester_eligibility_evidence_reference']);
        self::assertSame('low', DB::table('support_tickets')->where('id', $ticket->value)->value('urgency'));
        self::assertSame(2, $operations->assessTriage(
            $ticket, 1, SupportTicketImpact::High, SupportTicketUrgency::Medium, $actor, 'assess reported impact',
        ));
        $triageHistory = json_decode((string) DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
            ->where('revision', 2)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('support-requester-eligibility.fixture', $triageHistory['requester_eligibility_evidence_reference']);
        self::assertSame(2, $operations->assessTriage(
            $ticket, 1, SupportTicketImpact::High, SupportTicketUrgency::Medium, $actor, 'assess reported impact',
        ));
        self::assertSame('support_tickets.triage', $guard->calls[1]['operation']);
        self::assertSame('p3', $guard->calls[1]['before']['priority']);
        self::assertSame('p2', $guard->calls[1]['after']['priority']);
        (new SupportSlaMeasurementLedger)->record(
            CanonicalIdentifier::generate(), $ticket, 2, 'cycle-triage-breach', SupportSlaCycleType::Resolution,
            SupportSlaMeasurementOutcome::Breached, 'sla-policy', '1', 'sla-calendar', '1', 'Asia/Kolkata',
            new \DateTimeImmutable('2027-01-01T06:00:00Z'), 900, 'support-triage-breach-'.$ticket->value,
            $actor, 'record breached resolution before priority change',
        );
        self::assertSame(3, $operations->assessTriage(
            $ticket, 2, SupportTicketImpact::High, SupportTicketUrgency::Medium,
            $actor, 'agent validates priority', SupportTicketPriority::P1,
        ));
        self::assertSame('p1', $guard->calls[2]['after']['priority']);
        self::assertSame(3, DB::table('support_ticket_history')->where('ticket_id', $ticket->value)->count());
        $history = DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
            ->where('revision', 3)->first();
        self::assertNotNull($history);
        self::assertSame($actor->value, $history->actor_reference);
        self::assertSame('submitted', $history->from_state);
        self::assertSame('submitted', $history->to_state);
        self::assertSame('agent validates priority', $history->reason);
        $snapshot = json_decode($history->snapshot, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['impact' => 'high', 'urgency' => 'medium', 'priority' => 'p1'], [
            'impact' => $snapshot['impact'], 'urgency' => $snapshot['urgency'], 'priority' => $snapshot['priority'],
        ]);
        self::assertSame('p1', DB::table('support_tickets')->where('id', $ticket->value)->value('priority'));
        self::assertSame(1, DB::table('support_ticket_sla_measurements')->where('ticket_id', $ticket->value)
            ->where('outcome', 'breached')->count());

        try {
            $operations->assessTriage(
                $ticket, 2, SupportTicketImpact::Low, SupportTicketUrgency::Low, $actor, 'reject stale assessment',
            );
            self::fail('A stale triage revision was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket is unavailable or stale.', $exception->getMessage());
        }
        self::assertSame(3, DB::table('support_ticket_history')->where('ticket_id', $ticket->value)->count());
        $operations->transition($ticket, 3, SupportTicketState::Cancelled, $actor, 'cancel after triage');
        try {
            $operations->assessTriage(
                $ticket, 4, SupportTicketImpact::High, SupportTicketUrgency::High, $actor, 'reject terminal triage',
            );
            self::fail('A terminal Support ticket was triaged.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket triage is unavailable.', $exception->getMessage());
        }
        self::assertSame(4, DB::table('support_ticket_history')->where('ticket_id', $ticket->value)->count());

        $securityTicket = CanonicalIdentifier::generate();
        $operations->create(
            $securityTicket, 'TKT-000032', 'security_incident', 'Security event', 'Potential security impact.',
            'requester-32', 'account-32', 'organization-32', 'service-32', 'provider-32', 'provider-32',
            'support-ticket-key-32', $actor, 'materialize security ticket',
        );
        $operations->assessTriage(
            $securityTicket, 1, SupportTicketImpact::High, SupportTicketUrgency::High,
            $actor, 'classify security incident',
        );
        try {
            $operations->assessTriage(
                $securityTicket, 2, SupportTicketImpact::Low, SupportTicketUrgency::Low,
                $actor, 'reject security priority reduction', SupportTicketPriority::P4,
            );
            self::fail('Security incident priority was reduced.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Security incident priority cannot be reduced.', $exception->getMessage());
        }
        self::assertSame(2, DB::table('support_ticket_history')->where('ticket_id', $securityTicket->value)->count());
    }

    public function test_ticket_creation_rejects_caller_selected_provider_before_authorization_or_write(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
            }
        };
        $operations = $this->operations($guard, new SyntheticSupportTicketRoutingResolver('provider-current'));
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        try {
            $operations->create(
                $ticket, 'TKT-ROUTE-01', 'question', 'Question', 'Please advise.',
                'requester-route', 'account-route', 'organization-route', 'unit-route',
                'provider-forged', 'provider-forged', 'support-ticket-route-key', $actor,
                'reject caller selected provider',
            );
            self::fail('Ticket creation accepted caller-selected provider routing.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket routing evidence is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, $guard->calls);
        self::assertFalse(DB::table('support_tickets')->where('id', $ticket->value)->exists());
    }

    public function test_authorized_operations_pass_exact_support_record_binding_to_the_guard(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            /** @var array<int,array{operation:string,before:array<string,mixed>,after:array<string,mixed>}> */
            public array $calls = [];
            /** @var list<int> */
            public array $transactionLevels = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls[] = ['operation' => $operation, 'before' => $before, 'after' => $after];
                $this->transactionLevels[] = DB::transactionLevel();
            }
        };
        $operations = $this->operations($guard);
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($operations, $ticket, $actor): void {
            $operations->create(
                $ticket, 'TKT-000007', 'question', 'Question', 'Please advise.',
                'requester-7', 'account-7', 'organization-7', 'unit-7', 'provider-7', 'provider-7',
                'support-ticket-key-7', $actor, 'authorized ticket create',
            );
            $operations->assessTriage($ticket, 1, SupportTicketImpact::Medium, SupportTicketUrgency::Medium,
                $actor, 'triage before assignment');
            $this->assignResponsibility($ticket, 2, $actor);
            $operations->transition($ticket, 2, SupportTicketState::InProgress, $actor, 'authorized triage');
            $operations->transition(
                $ticket, 3, SupportTicketState::AwaitingCustomer, $actor, 'awaiting customer response',
                'provide the current order number and the date the issue began',
            );
            self::assertSame('provide the current order number and the date the issue began',
                DB::table('support_tickets')->where('id', $ticket->value)->value('customer_wait_action'));
            $waitHistory = DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
                ->where('revision', 4)->value('snapshot');
            self::assertIsString($waitHistory);
            self::assertSame('provide the current order number and the date the issue began',
                json_decode($waitHistory, true, flags: JSON_THROW_ON_ERROR)['customer_wait_action']);
            $operations->transition(
                $ticket, 4, SupportTicketState::InProgress, $actor, 'customer response received',
            );
            $operations->transition($ticket, 5, SupportTicketState::Resolved, $actor, 'resolved with verified outcome');
        });
        $operations->create(
            $ticket, 'TKT-000007', 'question', 'Question', 'Please advise.',
            'requester-7', 'account-7', 'organization-7', 'unit-7', 'provider-7', 'provider-7',
            'support-ticket-key-7', $actor, 'authorized ticket create',
        );
        try {
            $operations->create(
                $ticket, 'TKT-000007', 'question', 'Question', 'Please advise.',
                'requester-7', 'account-7', 'organization-7', 'unit-7', 'provider-7', 'provider-7',
                'support-ticket-key-7', $actor, 'replay with a different audit reason',
            );
            self::fail('A Support ticket request key was rebound to a different audit reason.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Attempt conflict or uncertain outcome.', $exception->getMessage());
        }
        $operations->transition(
            $ticket, 3, SupportTicketState::AwaitingCustomer, $actor, 'awaiting customer response',
            'provide the current order number and the date the issue began',
        );
        $operations->transition($ticket, 6, SupportTicketState::InProgress, $actor, 'verified reopening');

        self::assertCount(7, $guard->calls);
        self::assertSame('support_tickets.create', $guard->calls[0]['operation']);
        self::assertSame('support', $guard->calls[0]['after']['record_family']);
        self::assertSame($ticket->value, $guard->calls[0]['after']['record_id']);
        self::assertSame('support_tickets.triage', $guard->calls[1]['operation']);
        self::assertSame('support_tickets.transition', $guard->calls[2]['operation']);
        self::assertSame($ticket->value, $guard->calls[2]['before']['record_id']);
        self::assertSame('desk-eligible', $guard->calls[2]['before']['current_responsibility']['desk_reference']);
        self::assertSame('queue-eligible', $guard->calls[2]['before']['current_responsibility']['queue_reference']);
        self::assertSame('support_tickets.transition', $guard->calls[3]['operation']);
        self::assertSame(SupportTicketState::AwaitingCustomer->value, $guard->calls[3]['after']['state']);
        self::assertSame('provide the current order number and the date the issue began',
            $guard->calls[3]['after']['customer_wait_action']);
        self::assertSame(SupportTicketState::Resolved->value, $guard->calls[5]['after']['state']);
        self::assertSame(SupportTicketState::InProgress->value, $guard->calls[6]['after']['state']);
        self::assertSame([3, 3, 3, 3, 3, 3, 3], $guard->transactionLevels);
        self::assertSame(
            1,
            DB::table('durable_outbox')
                ->where('event', SupportNotificationExecutionContracts::TICKET_SUBMITTED)->count(),
        );
        $payload = json_decode(
            (string) DB::table('durable_outbox')
                ->where('event', SupportNotificationExecutionContracts::TICKET_SUBMITTED)->value('payload'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame([
            'ticket_reference' => 'TKT-000007',
            'state' => SupportTicketState::Submitted->value,
            'support_scope_reference' => 'organization-7',
        ], $payload);
        self::assertSame(
            1,
            DB::table('durable_outbox')
                ->where('event', SupportNotificationExecutionContracts::TICKET_AWAITING_CUSTOMER)->count(),
        );
        $awaitingPayload = json_decode(
            (string) DB::table('durable_outbox')
                ->where('event', SupportNotificationExecutionContracts::TICKET_AWAITING_CUSTOMER)->value('payload'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        self::assertSame([
            'ticket_reference' => 'TKT-000007',
            'state' => SupportTicketState::AwaitingCustomer->value,
            'support_scope_reference' => 'organization-7',
        ], $awaitingPayload);
        foreach ([
            SupportNotificationExecutionContracts::TICKET_RESOLVED => SupportTicketState::Resolved,
            SupportNotificationExecutionContracts::TICKET_REOPENED => SupportTicketState::InProgress,
        ] as $event => $state) {
            self::assertSame(1, DB::table('durable_outbox')->where('event', $event)->count());
            $eventPayload = json_decode(
                (string) DB::table('durable_outbox')->where('event', $event)->value('payload'),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
            self::assertSame($state->value, $eventPayload['state']);
            self::assertSame('TKT-000007', $eventPayload['ticket_reference']);
            self::assertSame('organization-7', $eventPayload['support_scope_reference']);
        }
    }

    public function test_guard_rejection_prevents_ticket_materialization(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                throw new InvalidArgumentException('Support authority unavailable.');
            }
        };
        $operations = $this->operations($guard);
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        try {
            DB::transaction(function () use ($operations, $ticket, $actor): void {
                $operations->create(
                    $ticket, 'TKT-000008', 'question', 'Question', 'Please advise.',
                    'requester-8', 'account-8', 'organization-8', 'unit-8', 'provider-8', 'provider-8',
                    'support-ticket-key-8', $actor, 'rejected ticket create',
                );
            });
            self::fail('Rejected Support ticket was materialized.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support authority unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('support_tickets')->where('id', $ticket->value)->count());
        self::assertSame(
            0,
            DB::table('durable_outbox')
                ->where('event', SupportNotificationExecutionContracts::TICKET_SUBMITTED)->count(),
        );
    }

    public function test_terminal_ticket_events_include_exact_revision_and_replay_once(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void {}
        };
        $operations = $this->operations($guard);
        $actor = CanonicalIdentifier::generate();
        $cancelled = CanonicalIdentifier::generate();
        $rejected = CanonicalIdentifier::generate();
        $closed = CanonicalIdentifier::generate();

        foreach (
            [[$cancelled, 'TKT-000021'], [$rejected, 'TKT-000022'], [$closed, 'TKT-000023']]
            as [$ticket, $reference]
        ) {
            $operations->create(
                $ticket, $reference, 'question', 'Terminal ticket', 'Details.',
                'requester-21', 'account-21', 'organization-21', 'unit-21', 'provider-21', 'provider-21',
                'terminal-ticket-'.$reference, $actor, 'materialize terminal ticket',
            );
        }
        $operations->assessTriage($closed, 1, SupportTicketImpact::Medium, SupportTicketUrgency::Medium,
            $actor, 'triage before assignment');
        $this->assignResponsibility($closed, 2, $actor);
        $operations->transition($cancelled, 1, SupportTicketState::Cancelled, $actor, 'cancel ticket');
        $operations->transition($rejected, 1, SupportTicketState::Rejected, $actor, 'reject ticket');
        $operations->transition($closed, 2, SupportTicketState::InProgress, $actor, 'triage ticket');
        $operations->transition($closed, 3, SupportTicketState::Resolved, $actor, 'resolve ticket');
        $operations->transition($closed, 4, SupportTicketState::Closed, $actor, 'close ticket');

        self::assertSame(2, $operations->transition(
            $cancelled, 1, SupportTicketState::Cancelled, $actor, 'cancel ticket',
        ));
        self::assertSame(2, $operations->transition(
            $rejected, 1, SupportTicketState::Rejected, $actor, 'reject ticket',
        ));
        self::assertSame(5, $operations->transition(
            $closed, 4, SupportTicketState::Closed, $actor, 'close ticket',
        ));

        foreach ([
            SupportNotificationExecutionContracts::TICKET_CANCELLED => [
                'ticket_reference' => 'TKT-000021', 'state' => SupportTicketState::Cancelled->value,
                'close_revision' => 2, 'support_scope_reference' => 'organization-21',
            ],
            SupportNotificationExecutionContracts::TICKET_REJECTED => [
                'ticket_reference' => 'TKT-000022', 'state' => SupportTicketState::Rejected->value,
                'rejection_revision' => 2, 'support_scope_reference' => 'organization-21',
            ],
            SupportNotificationExecutionContracts::TICKET_CLOSED => [
                'ticket_reference' => 'TKT-000023', 'state' => SupportTicketState::Closed->value,
                'close_revision' => 5, 'support_scope_reference' => 'organization-21',
            ],
        ] as $event => $expectedPayload) {
            self::assertSame(1, DB::table('durable_outbox')->where('event', $event)->count());
            $payload = json_decode((string) DB::table('durable_outbox')->where('event', $event)->value('payload'), true,
                flags: JSON_THROW_ON_ERROR);
            self::assertSame($expectedPayload, $payload);
        }

        try {
            $operations->transition($cancelled, 2, SupportTicketState::InProgress, $actor, 'reopen terminal ticket');
            self::fail('A terminal ticket was transitioned back to active.');
        } catch (InvalidArgumentException) {
            self::assertSame(1, DB::table('durable_outbox')
                ->where('event', SupportNotificationExecutionContracts::TICKET_CANCELLED)->count());
        }
    }

    private function operations(
        AuthorityChangeGuard $guard,
        ?SupportTicketRoutingResolver $routing = null,
    ): AuthorizedSupportTicketOperations
    {
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);

        return new AuthorizedSupportTicketOperations(
            new SupportTicketLedger,
            $guard,
            new ExecutionTransaction($events),
            routing: $routing ?? new SyntheticSupportTicketRoutingResolver,
        );
    }

    public function test_submitted_ticket_cannot_enter_progress_without_current_responsibility(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
            }
        };
        $operations = $this->operations($guard);
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $operations->create(
            $ticket, 'TKT-000099', 'question', 'Question', 'Please advise.',
            'requester-99', 'account-99', 'organization-99', 'unit-99', 'provider-99', 'provider-99',
            'support-ticket-key-99', $actor, 'create without responsibility',
        );
        $operations->assessTriage($ticket, 1, SupportTicketImpact::Low, SupportTicketUrgency::Low,
            $actor, 'triage without assignment');

        try {
            $operations->transition($ticket, 2, SupportTicketState::InProgress, $actor, 'reject unassigned triage');
            self::fail('An unassigned ticket entered In Progress.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket requires current responsibility for this operation.', $exception->getMessage());
        }
        self::assertSame(2, $guard->calls);
        self::assertSame(SupportTicketState::Submitted->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    public function test_submitted_ticket_cannot_enter_progress_without_triage_even_when_assigned(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
            }
        };
        $operations = $this->operations($guard);
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $operations->create(
            $ticket, 'TKT-000100', 'question', 'Question', 'Please advise.',
            'requester-100', 'account-100', 'organization-100', 'unit-100', 'provider-100', 'provider-100',
            'support-ticket-key-100', $actor, 'create assigned untriaged ticket',
            SupportTicketImpact::High, SupportTicketUrgency::High,
        );
        $this->assignResponsibility($ticket, 1, $actor);

        try {
            $operations->transition($ticket, 1, SupportTicketState::InProgress, $actor, 'reject untriaged start');
            self::fail('An assigned but untriaged ticket entered In Progress.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket requires triage before entering progress.', $exception->getMessage());
        }
        self::assertSame(1, $guard->calls);
        self::assertSame(SupportTicketState::Submitted->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    public function test_responsible_desk_is_required_to_mark_customer_wait(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
            }
        };
        $operations = $this->operations($guard);
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $operations->create(
            $ticket, 'TKT-000101', 'question', 'Question', 'Please advise.',
            'requester-101', 'account-101', 'organization-101', 'unit-101', 'provider-101', 'provider-101',
            'support-ticket-key-101', $actor, 'create unassigned ticket',
        );
        $operations->assessTriage($ticket, 1, SupportTicketImpact::Low, SupportTicketUrgency::Low,
            $actor, 'triage unassigned ticket');
        DB::transaction(fn () => (new SupportTicketLedger)->transition(
            $ticket, 2, SupportTicketState::InProgress, $actor, 'materialize active test fixture',
        ));

        try {
            $operations->transition($ticket, 3, SupportTicketState::AwaitingCustomer, $actor,
                'request necessary customer information');
            self::fail('An unassigned ticket entered customer waiting.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket requires current responsibility for this operation.',
                $exception->getMessage());
        }
        self::assertSame(2, $guard->calls);
        self::assertSame(SupportTicketState::InProgress->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    public function test_customer_wait_requires_a_specific_persisted_action(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->calls++;
            }
        };
        $operations = $this->operations($guard);
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($operations, $ticket, $actor): void {
            $operations->create(
                $ticket, 'TKT-000102', 'question', 'Question', 'Please advise.',
                'requester-102', 'account-102', 'organization-102', 'unit-102', 'provider-102', 'provider-102',
                'support-ticket-key-102', $actor, 'create customer wait test ticket',
            );
            $operations->assessTriage($ticket, 1, SupportTicketImpact::Low, SupportTicketUrgency::Low,
                $actor, 'triage customer wait test ticket');
            $this->assignResponsibility($ticket, 2, $actor);
            $operations->transition($ticket, 2, SupportTicketState::InProgress, $actor,
                'start customer wait test ticket');
        });

        try {
            $operations->transition($ticket, 3, SupportTicketState::AwaitingCustomer, $actor,
                'await customer response');
            self::fail('A customer wait without a specific action was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('A specific Support customer action is required.', $exception->getMessage());
        }
        self::assertSame(3, $guard->calls);
        self::assertSame(SupportTicketState::InProgress->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
        self::assertNull(DB::table('support_tickets')->where('id', $ticket->value)->value('customer_wait_action'));
    }

    private function assignResponsibility(CanonicalIdentifier $ticket, int $revision, CanonicalIdentifier $actor): void
    {
        DB::transaction(fn () => (new SupportResponsibilityLedger)->assign(
            CanonicalIdentifier::generate(), $ticket, $revision,
            'assignment-'.$ticket->value, 'desk-eligible', 'queue-eligible', $actor->value,
            'assignment-eligibility.fixture',
            'test-assignment-'.$ticket->value, $actor, 'synthetic eligible Support assignment',
        ));
    }
}

/** Synthetic routing facts are confined to operation-level tests. */
final class SyntheticSupportTicketRoutingResolver implements SupportTicketRoutingResolver
{
    public function __construct(
        private readonly ?string $providerOverride = null,
        private readonly ?string $originalProviderOverride = null,
        private readonly ?int $providerRelationshipVersion = 4,
        private readonly SupportTicketContext $ticketContext = SupportTicketContext::Customer,
    ) {}

    public function resolve(
        string $requesterReference,
        string $accountContextReference,
        string $scopeReference,
        string $affectedEntityReference,
    ): SupportTicketRoutingEvidence
    {
        preg_match('/([0-9]+)$/D', $affectedEntityReference, $matches);
        $provider = $this->providerOverride ?? 'provider-'.($matches[1] ?? 'fixture');

        return new SupportTicketRoutingEvidence(
            $requesterReference, 'support-requester-eligibility.fixture', $accountContextReference,
            $scopeReference, $affectedEntityReference, $provider,
            $this->providerRelationshipVersion, $this->originalProviderOverride ?? $provider, $this->ticketContext,
        );
    }
}
