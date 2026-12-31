<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use App\Application\Support\AuthorizedSupportConversationOperations;
use App\Application\Support\SupportConversationLedger;
use App\Application\Support\SupportConversationProjection;
use App\Application\Support\SupportNotificationExecutionContracts;
use App\Application\Support\SupportParticipantLedger;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportConversationOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_conversation_append_uses_exact_support_binding(): void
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
                    || ($after['record_type'] ?? null) !== 'support_conversation_message'
                    || ($after['ticket_id'] ?? null) === null) {
                    throw new InvalidArgumentException('Support conversation binding unavailable.');
                }
            }
        };
        $tickets = new SupportTicketLedger;
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $operations = new AuthorizedSupportConversationOperations(
            new SupportConversationLedger, $tickets, $guard, new SupportParticipantLedger,
            new ExecutionTransaction($events),
        );
        $ticket = CanonicalIdentifier::generate();
        $message = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $operations, $ticket, $message, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000042', 'question', 'Authorized conversation ticket', 'Details.',
                'requester-42', 'account-42', 'organization-42', 'unit-42', 'provider-42', 'provider-42',
                'support-ticket-key-42', $actor, 'materialize authorized conversation ticket',
            );
            $operations->append(
                $message, $ticket, 1, 'MSG-000005', SupportConversationProjection::ProviderInternalNote,
                'provider-42', null, $actor, 'Authorized internal note.', 'support-message-key-44', $actor,
                'authorized internal note',
            );
        });

        self::assertSame(['support_conversation.append'], $guard->operations);
        self::assertSame([3], $guard->transactionLevels);
    }

    public function test_reply_binds_authorship_to_the_current_provider_agent_participant(): void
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
                if (! in_array($after['author_participant_role'] ?? null, ['provider_agent', 'customer'], true)
                    || ($after['author_participant_id'] ?? null) !== ($after['author_reference'] ?? null)
                    || ! in_array($after['participant_reference'] ?? null, ['agent-44', 'requester-44'], true)
                    || ($after['participant_purpose'] ?? null) !== 'support.conversation'
                    || ($after['participant_revision'] ?? null) !== 1) {
                    throw new InvalidArgumentException('Support reply author binding unavailable.');
                }
            }
        };
        $tickets = new SupportTicketLedger;
        $participants = new SupportParticipantLedger;
        $events = new EventRegistry;
        SupportNotificationExecutionContracts::register($events);
        $operations = new AuthorizedSupportConversationOperations(
            new SupportConversationLedger, $tickets, $guard, $participants, new ExecutionTransaction($events),
        );
        $ticket = CanonicalIdentifier::generate();
        $participant = CanonicalIdentifier::generate();
        $message = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $participants, $operations, $ticket, $participant, $message, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000044', 'question', 'Agent reply ticket', 'Details.',
                'requester-44', 'account-44', 'organization-44', 'unit-44', 'provider-44', 'provider-44',
                'support-ticket-key-44', $actor, 'materialize agent reply ticket',
            );
            $participants->add(
                $participant, $ticket, 'agent-44', 'provider_agent', 'provider-44',
                'support.conversation', 'synthetic-membership:44', 'normal', 'support-participant-key-44', $actor,
                'grant agent reply participant',
            );
            $operations->appendReply(
                $message, $ticket, 1, 'MSG-000007', 'provider-44', $participant, 'agent-44',
                'Agent reply.', 'support-message-key-46', $actor, 'append agent reply',
            );
        });

        self::assertSame($message->value, $operations->appendReply(
            $message, $ticket, 1, 'MSG-000007', 'provider-44', $participant, 'agent-44',
            'Agent reply.', 'support-message-key-46', $actor, 'append agent reply',
        )->value);
        try {
            $operations->appendReply(
                $message, $ticket, 1, 'MSG-000007', 'provider-44', $participant, 'agent-44',
                'Changed reply body.', 'support-message-key-46', $actor, 'append agent reply',
            );
            self::fail('A changed reply body reused the committed idempotency key.');
        } catch (InvalidArgumentException) {
            self::assertSame(1, DB::table('durable_outbox')
                ->where('event', SupportNotificationExecutionContracts::TICKET_AGENT_REPLY)->count());
        }

        $customerParticipant = CanonicalIdentifier::generate();
        $customerMessage = CanonicalIdentifier::generate();
        DB::transaction(function () use ($participants, $ticket, $customerParticipant, $actor): void {
            $participants->add(
                $customerParticipant, $ticket, 'requester-44', 'customer', 'organization-44',
                'support.conversation', 'synthetic-customer-membership:44', 'normal',
                'support-customer-participant-key-44', $actor, 'grant customer reply participant',
            );
        });
        $operations->appendReply(
            $customerMessage, $ticket, 1, 'MSG-000008', 'organization-44',
            $customerParticipant, 'requester-44', 'Customer reply.', 'support-message-key-47',
            $actor, 'append customer reply',
        );

        self::assertSame($participant->value, DB::table('support_ticket_messages')->value('author_participant_id'));
        self::assertSame('provider_agent', DB::table('support_ticket_messages')->value('author_participant_role'));
        self::assertSame('customer_reply', DB::table('support_ticket_messages')->value('projection'));
        self::assertSame([3, 2, 2], $guard->transactionLevels);
        self::assertSame(1, DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_AGENT_REPLY)->count());
        $payload = json_decode((string) DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_AGENT_REPLY)->value('payload'), true,
            flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'ticket_reference' => 'TKT-000044',
            'message_reference' => 'MSG-000007',
            'conversation_revision' => 1,
            'support_scope_reference' => 'organization-44',
        ], $payload);
        self::assertArrayNotHasKey('body', $payload);
        self::assertSame(1, DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_CUSTOMER_REPLY)->count());
        $customerPayload = json_decode((string) DB::table('durable_outbox')
            ->where('event', SupportNotificationExecutionContracts::TICKET_CUSTOMER_REPLY)->value('payload'), true,
            flags: JSON_THROW_ON_ERROR);
        self::assertSame([
            'ticket_reference' => 'TKT-000044',
            'message_reference' => 'MSG-000008',
            'conversation_revision' => 1,
            'support_scope_reference' => 'organization-44',
        ], $customerPayload);
    }
}
