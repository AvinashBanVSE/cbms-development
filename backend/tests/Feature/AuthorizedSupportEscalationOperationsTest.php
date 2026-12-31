<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Support\AuthorizedSupportEscalationOperations;
use App\Application\Support\SupportEscalationLedger;
use App\Application\Support\SupportEscalationState;
use App\Application\Support\SupportNotificationExecutionContracts;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportEscalationOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_escalation_operations_use_central_authority(): void
    {
        $guard = new class implements AuthorityChangeGuard
        {
            /** @var list<string> */
            public array $operations = [];
            /** @var list<int> */
            public array $transactionLevels = [];
            /** @var list<array<string,mixed>> */
            public array $afterFacts = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->operations[] = $operation;
                $this->transactionLevels[] = DB::transactionLevel();
                $this->afterFacts[] = $after;
                if (($after['record_family'] ?? null) !== 'support'
                    || ($after['record_type'] ?? null) !== 'support_escalation'
                    || ($after['source_ticket_id'] ?? null) === null) {
                    throw new InvalidArgumentException('Support escalation binding unavailable.');
                }
                if ($operation === 'support_escalations.create'
                    && (($before['record_family'] ?? null) !== 'support'
                        || ($before['record_type'] ?? null) !== 'support_ticket'
                        || ($before['record_id'] ?? null) !== ($after['source_ticket_id'] ?? null)
                        || ($before['scope_reference'] ?? null) === null)) {
                    throw new InvalidArgumentException('Support escalation binding unavailable.');
                }
                if ($operation === 'support_escalations.transition'
                    && (($before['source_ticket_id'] ?? null) === null
                        || ($before['source_ticket_context']['record_type'] ?? null) !== 'support_ticket'
                        || ($before['source_ticket_context']['record_id'] ?? null) !== $before['source_ticket_id']
                        || ($before['source_ticket_context']['scope_reference'] ?? null) === null)) {
                    throw new InvalidArgumentException('Support escalation ticket context unavailable.');
                }
            }
        };
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $tickets = new SupportTicketLedger;
        $operations = new AuthorizedSupportEscalationOperations(
            new SupportEscalationLedger, $guard, $tickets, new ExecutionTransaction($events),
        );
        $escalation = CanonicalIdentifier::generate();
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($operations, $escalation, $ticket, $actor): void {
            DB::table('support_tickets')->insert([
                'id' => $ticket->value, 'ticket_reference' => 'TKT-000065', 'ticket_type' => 'question',
                'subject' => 'Authorized escalation ticket', 'description' => 'Details.',
                'requester_reference' => 'requester-65', 'account_context_reference' => 'account-65',
                'scope_reference' => 'organization-65', 'affected_entity_reference' => 'unit-65',
                'original_provider_reference' => 'provider-65', 'current_provider_reference' => 'provider-65',
                'state' => 'submitted', 'revision' => 1, 'idempotency_key' => 'support-ticket-key-65',
                'actor_reference' => $actor->value, 'reason' => 'materialize authorized escalation ticket',
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('support_ticket_history')->insert([
                'id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value, 'revision' => 1,
                'from_state' => null, 'to_state' => 'submitted', 'actor_reference' => $actor->value,
                'reason' => 'materialize authorized escalation ticket', 'snapshot' => '{}', 'recorded_at' => now(),
            ]);
            $operations->create(
                $escalation, 'ESC-000003', $ticket, 'hierarchical', 'desk-65', 'desk-66',
                '{"minimum_context":"service-impact"}', 'support-escalation-key-65', $actor,
                'create authorized escalation',
            );
            $operations->transition($escalation, 1, SupportEscalationState::Accepted, $actor, 'accept authorized escalation');
        });
        $operations->create(
            $escalation, 'ESC-000003', $ticket, 'hierarchical', 'desk-65', 'desk-66',
            '{"minimum_context":"service-impact"}', 'support-escalation-key-65', $actor,
            'create authorized escalation',
        );
        self::assertSame(
            2,
            $operations->transition($escalation, 1, SupportEscalationState::Accepted, $actor, 'accept authorized escalation'),
        );

        self::assertSame(['support_escalations.create', 'support_escalations.transition'], $guard->operations);
        self::assertSame([3, 3], $guard->transactionLevels);
        self::assertSame(hash('sha256', '{"minimum_context":"service-impact"}'),
            $guard->afterFacts[0]['authorized_payload_fingerprint']);
        self::assertArrayNotHasKey('authorized_payload', $guard->afterFacts[0]);
        self::assertSame(2, DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_ESCALATION)->count());
        $payload = json_decode((string) DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_ESCALATION)
            ->where('payload->state', SupportEscalationState::Accepted->value)->value('payload'), true,
            flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'ticket_reference' => 'TKT-000065',
            'escalation_reference' => 'ESC-000003',
            'state' => SupportEscalationState::Accepted->value,
            'support_scope_reference' => 'organization-65',
        ], $payload);
        $creationPayload = json_decode((string) DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_ESCALATION)->value('payload'), true,
            flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'ticket_reference' => 'TKT-000065',
            'escalation_reference' => 'ESC-000003',
            'state' => SupportEscalationState::Pending->value,
            'support_scope_reference' => 'organization-65',
        ], $creationPayload);
    }

    public function test_invalid_escalation_payload_is_rejected_before_authority_evaluation(): void
    {
        $authorityCalls = 0;
        $guard = new class($authorityCalls) implements AuthorityChangeGuard
        {
            public function __construct(private int &$authorityCalls) {}

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                $this->authorityCalls++;
            }
        };
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $operations = new AuthorizedSupportEscalationOperations(
            new SupportEscalationLedger, $guard, new SupportTicketLedger, new ExecutionTransaction($events),
        );

        try {
            $operations->create(
                CanonicalIdentifier::generate(), 'ESC-000099', CanonicalIdentifier::generate(), 'functional',
                'desk-99', 'desk-100', '[]', 'support-escalation-invalid-payload', CanonicalIdentifier::generate(),
                'reject non-object escalation payload',
            );
            self::fail('A non-object escalation payload was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support escalation payload must be an object.', $exception->getMessage());
        }

        self::assertSame(0, $authorityCalls);
    }
}
