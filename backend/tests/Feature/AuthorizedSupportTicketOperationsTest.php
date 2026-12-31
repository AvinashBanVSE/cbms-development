<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Support\AuthorizedSupportTicketOperations;
use App\Application\Support\SupportNotificationExecutionContracts;
use App\Application\Support\SupportTicketLedger;
use App\Application\Support\SupportTicketState;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportTicketOperationsTest extends TestCase
{
    use DatabaseTransactions;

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
            $operations->transition($ticket, 1, SupportTicketState::InProgress, $actor, 'authorized triage');
            $operations->transition(
                $ticket, 2, SupportTicketState::AwaitingCustomer, $actor, 'awaiting customer response',
            );
            $operations->transition(
                $ticket, 3, SupportTicketState::InProgress, $actor, 'customer response received',
            );
            $operations->transition($ticket, 4, SupportTicketState::Resolved, $actor, 'resolved with verified outcome');
        });
        $operations->create(
            $ticket, 'TKT-000007', 'question', 'Question', 'Please advise.',
            'requester-7', 'account-7', 'organization-7', 'unit-7', 'provider-7', 'provider-7',
            'support-ticket-key-7', $actor, 'authorized ticket create',
        );
        $operations->transition(
            $ticket, 2, SupportTicketState::AwaitingCustomer, $actor, 'awaiting customer response',
        );
        $operations->transition($ticket, 5, SupportTicketState::InProgress, $actor, 'verified reopening');

        self::assertCount(6, $guard->calls);
        self::assertSame('support_tickets.create', $guard->calls[0]['operation']);
        self::assertSame('support', $guard->calls[0]['after']['record_family']);
        self::assertSame($ticket->value, $guard->calls[0]['after']['record_id']);
        self::assertSame('support_tickets.transition', $guard->calls[1]['operation']);
        self::assertSame($ticket->value, $guard->calls[1]['before']['record_id']);
        self::assertSame('support_tickets.transition', $guard->calls[2]['operation']);
        self::assertSame(SupportTicketState::AwaitingCustomer->value, $guard->calls[2]['after']['state']);
        self::assertSame(SupportTicketState::Resolved->value, $guard->calls[4]['after']['state']);
        self::assertSame(SupportTicketState::InProgress->value, $guard->calls[5]['after']['state']);
        self::assertSame([3, 3, 3, 3, 3, 3], $guard->transactionLevels);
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
        $operations->transition($cancelled, 1, SupportTicketState::Cancelled, $actor, 'cancel ticket');
        $operations->transition($rejected, 1, SupportTicketState::Rejected, $actor, 'reject ticket');
        $operations->transition($closed, 1, SupportTicketState::InProgress, $actor, 'triage ticket');
        $operations->transition($closed, 2, SupportTicketState::Resolved, $actor, 'resolve ticket');
        $operations->transition($closed, 3, SupportTicketState::Closed, $actor, 'close ticket');

        self::assertSame(2, $operations->transition(
            $cancelled, 1, SupportTicketState::Cancelled, $actor, 'cancel ticket',
        ));
        self::assertSame(2, $operations->transition(
            $rejected, 1, SupportTicketState::Rejected, $actor, 'reject ticket',
        ));
        self::assertSame(4, $operations->transition(
            $closed, 3, SupportTicketState::Closed, $actor, 'close ticket',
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
                'close_revision' => 4, 'support_scope_reference' => 'organization-21',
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

    private function operations(AuthorityChangeGuard $guard): AuthorizedSupportTicketOperations
    {
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);

        return new AuthorizedSupportTicketOperations(
            new SupportTicketLedger,
            $guard,
            new ExecutionTransaction($events),
        );
    }
}
