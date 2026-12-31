<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Support\AuthorizedSupportResponsibilityOperations;
use App\Application\Support\FailClosedSupportResponsibilityAssignmentEligibilityResolver;
use App\Application\Support\SupportResponsibilityAssignmentEligibilityEvidence;
use App\Application\Support\SupportResponsibilityAssignmentEligibilityResolver;
use App\Application\Support\SupportNotificationExecutionContracts;
use App\Application\Support\SupportResponsibilityLedger;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportResponsibilityOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_assignment_eligibility_evidence_binds_ticket_provider_scope_desk_queue_and_agent(): void
    {
        $ticket = CanonicalIdentifier::generate();
        $evidence = new SupportResponsibilityAssignmentEligibilityEvidence(
            $ticket, 'scope-1', 'provider-1', 'desk-1', 'queue-1', 'agent-1', 'eligibility:fixture',
        );
        $snapshot = [
            'record_type' => 'support_ticket', 'record_id' => $ticket->value,
            'scope_reference' => 'scope-1', 'current_provider_reference' => 'provider-1',
        ];

        self::assertTrue($evidence->matches($snapshot, 'desk-1', 'queue-1', 'agent-1'));
        self::assertFalse($evidence->matches($snapshot, 'desk-1', 'queue-2', 'agent-1'));
        self::assertFalse($evidence->matches($snapshot, 'desk-1', 'queue-1', 'agent-2'));
        self::assertFalse($evidence->matches([
            ...$snapshot, 'current_provider_reference' => 'provider-2',
        ], 'desk-1', 'queue-1', 'agent-1'));
    }

    public function test_assignment_eligibility_fails_closed_without_authoritative_desk_queue_and_agent_source(): void
    {
        $this->expectExceptionMessage('Support desk, queue or agent eligibility authority is unavailable.');
        (new FailClosedSupportResponsibilityAssignmentEligibilityResolver)->resolve(
            [], 'desk-unverified', 'queue-unverified', 'agent-unverified',
        );
    }

    public function test_assignment_operation_denies_without_eligibility_source_before_writing_responsibility_or_event(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                throw new InvalidArgumentException('Assignment authority must not be reached without eligibility evidence.');
            }
        };
        $tickets = new SupportTicketLedger;
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $operations = new AuthorizedSupportResponsibilityOperations(
            new SupportResponsibilityLedger, $tickets, $guard, new ExecutionTransaction($events),
        );
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($tickets, $operations, $ticket, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000053', 'question', 'Unqualified assignment ticket', 'Details.',
                'requester-53', 'account-53', 'organization-53', 'unit-53', 'provider-53', 'provider-53',
                'support-ticket-key-54', $actor, 'materialize unqualified assignment ticket',
            );
            try {
                $operations->assign(
                    CanonicalIdentifier::generate(), $ticket, 1, 'ASN-000005', 'desk-53', 'queue-53', 'agent-53',
                    'support-assignment-key-54', $actor, 'deny unqualified assignment',
                );
                self::fail('Assignment without current eligibility evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support desk, queue or agent eligibility authority is unavailable.', $exception->getMessage());
            }

            self::assertSame(0, DB::table('support_ticket_responsibilities')->where('ticket_id', $ticket->value)->count());
            self::assertSame(0, DB::table('durable_outbox')
                ->where('event', SupportNotificationExecutionContracts::TICKET_ASSIGNMENT_CHANGED)->count());
        });
    }

    public function test_responsibility_assignment_uses_central_exact_binding(): void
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
                    || ($after['record_type'] ?? null) !== 'support_ticket_responsibility'
                    || ($after['ticket_id'] ?? null) === null
                    || ($after['assignment_eligibility_evidence_reference'] ?? null) !== 'assignment-eligibility.fixture') {
                    throw new InvalidArgumentException('Support responsibility binding unavailable.');
                }
            }
        };
        $tickets = new SupportTicketLedger;
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $assignmentEligibility = new class implements SupportResponsibilityAssignmentEligibilityResolver
        {
            public function resolve(array $ticketSnapshot, string $deskReference, string $queueReference,
                ?string $agentReference): SupportResponsibilityAssignmentEligibilityEvidence
            {
                return new SupportResponsibilityAssignmentEligibilityEvidence(
                    CanonicalIdentifier::fromString((string) $ticketSnapshot['record_id']),
                    (string) $ticketSnapshot['scope_reference'],
                    (string) $ticketSnapshot['current_provider_reference'],
                    $deskReference,
                    $queueReference,
                    $agentReference,
                    'assignment-eligibility.fixture',
                );
            }
        };
        $operations = new AuthorizedSupportResponsibilityOperations(
            new SupportResponsibilityLedger, $tickets, $guard, new ExecutionTransaction($events),
            $assignmentEligibility,
        );
        $ticket = CanonicalIdentifier::generate();
        $responsibility = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $operations, $ticket, $responsibility, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000052', 'question', 'Authorized assignment ticket', 'Details.',
                'requester-52', 'account-52', 'organization-52', 'unit-52', 'provider-52', 'provider-52',
                'support-ticket-key-52', $actor, 'materialize authorized responsibility ticket',
            );
            $operations->assign(
                $responsibility, $ticket, 1, 'ASN-000004', 'desk-52', 'queue-52', 'agent-52',
                'support-assignment-key-53', $actor, 'authorized responsibility assignment',
            );
        });
        $operations->assign(
            $responsibility, $ticket, 1, 'ASN-000004', 'desk-52', 'queue-52', 'agent-52',
            'support-assignment-key-53', $actor, 'authorized responsibility assignment',
        );

        self::assertSame(['support_responsibility.assign'], $guard->operations);
        self::assertSame([3], $guard->transactionLevels);
        self::assertSame(1, DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_ASSIGNMENT_CHANGED)->count());
        $payload = json_decode((string) DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_ASSIGNMENT_CHANGED)->value('payload'), true,
            flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'ticket_reference' => 'TKT-000052',
            'assignment_reference' => 'ASN-000004',
            'support_scope_reference' => 'organization-52',
        ], $payload);
    }
}
