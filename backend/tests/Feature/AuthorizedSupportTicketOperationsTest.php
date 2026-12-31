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
        });
        $operations->create(
            $ticket, 'TKT-000007', 'question', 'Question', 'Please advise.',
            'requester-7', 'account-7', 'organization-7', 'unit-7', 'provider-7', 'provider-7',
            'support-ticket-key-7', $actor, 'authorized ticket create',
        );

        self::assertCount(2, $guard->calls);
        self::assertSame('support_tickets.create', $guard->calls[0]['operation']);
        self::assertSame('support', $guard->calls[0]['after']['record_family']);
        self::assertSame($ticket->value, $guard->calls[0]['after']['record_id']);
        self::assertSame('support_tickets.transition', $guard->calls[1]['operation']);
        self::assertSame($ticket->value, $guard->calls[1]['before']['record_id']);
        self::assertSame([3, 3], $guard->transactionLevels);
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
