<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Support\AuthorizedInternalAssistanceOperations;
use App\Application\Support\InternalAssistanceRequestLedger;
use App\Application\Support\InternalAssistanceRequestState;
use App\Application\Support\SupportTicketLedger;
use App\Application\Support\SupportNotificationExecutionContracts;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedInternalAssistanceOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_authorized_iar_operations_preserve_source_ticket_binding(): void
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
                $this->operations[] = $operation;
                $this->transactionLevels[] = DB::transactionLevel();
                if (($after['record_family'] ?? null) !== 'support') {
                    throw new InvalidArgumentException('Support record family unavailable.');
                }
                if ($operation === 'support_iar.create'
                    && (($before['record_family'] ?? null) !== 'support'
                        || ($before['record_type'] ?? null) !== 'support_ticket'
                        || ($before['record_id'] ?? null) !== ($after['source_ticket_id'] ?? null)
                        || ($before['scope_reference'] ?? null) === null)) {
                    throw new InvalidArgumentException('Support IAR source binding unavailable.');
                }
                if ($operation === 'support_iar.transition'
                    && (($before['source_ticket_id'] ?? null) === null
                        || ($before['source_ticket_context']['record_type'] ?? null) !== 'support_ticket'
                        || ($before['source_ticket_context']['record_id'] ?? null) !== $before['source_ticket_id']
                        || ($before['source_ticket_context']['scope_reference'] ?? null) === null)) {
                    throw new InvalidArgumentException('Support IAR ticket context unavailable.');
                }
            }
        };
        $tickets = new SupportTicketLedger;
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $requestOperations = new AuthorizedInternalAssistanceOperations(
            new InternalAssistanceRequestLedger, $guard, $tickets, new ExecutionTransaction($events),
        );
        $ticket = CanonicalIdentifier::generate();
        $request = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $requestOperations, $ticket, $request, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000009', 'incident', 'Incident', 'Details.',
                'requester-9', 'account-9', 'organization-9', 'unit-9', 'provider-9', 'provider-9',
                'support-ticket-key-9', $actor, 'materialize IAR source',
            );
            $requestOperations->create(
                $request, 'IAR-000003', $ticket, 'provider-desk-9', 'main-portal-desk',
                'continuity.review', 'iar-key-3', $actor, 'authorized IAR create',
            );
            $requestOperations->transition(
                $request, 1, InternalAssistanceRequestState::Accepted, $actor, 'authorized IAR accept',
            );
            try {
                $requestOperations->transition(
                    $request, 1, InternalAssistanceRequestState::Rejected, $actor, 'reject stale IAR revision',
                );
                self::fail('Stale IAR revision must be rejected.');
            } catch (InvalidArgumentException) {
                // A stale revision is rejected before central authorization.
            }
        });
        self::assertSame(
            2,
            $requestOperations->transition(
                $request, 1, InternalAssistanceRequestState::Accepted, $actor, 'authorized IAR accept',
            ),
        );

        self::assertSame(['support_iar.create', 'support_iar.transition'], $guard->operations);
        self::assertSame([3, 3], $guard->transactionLevels);
        self::assertSame(1, DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_REQUEST_DECISION)->count());
        $payload = json_decode((string) DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_REQUEST_DECISION)->value('payload'), true,
            flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'ticket_reference' => 'TKT-000009',
            'request_reference' => 'IAR-000003',
            'decision' => InternalAssistanceRequestState::Accepted->value,
            'support_scope_reference' => 'organization-9',
        ], $payload);
    }

    public function test_iar_guard_rejection_prevents_creation(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                throw new InvalidArgumentException('IAR authority unavailable.');
            }
        };
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $operations = new AuthorizedInternalAssistanceOperations(
            new InternalAssistanceRequestLedger, $guard, new SupportTicketLedger, new ExecutionTransaction($events),
        );
        $ticket = CanonicalIdentifier::generate();
        $request = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        $this->expectException(InvalidArgumentException::class);
        DB::transaction(function () use ($operations, $ticket, $request, $actor): void {
            $operations->create(
                $request, 'IAR-000004', $ticket, 'provider-desk-10', 'main-portal-desk',
                'security.review', 'iar-key-4', $actor, 'rejected IAR create',
            );
        });
    }
}
