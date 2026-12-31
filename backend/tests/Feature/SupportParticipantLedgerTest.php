<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Support\SupportParticipantLedger;
use App\Application\Support\SupportTicketLedger;
use App\Application\Support\SupportTicketState;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Illuminate\Database\QueryException;
use Tests\TestCase;

final class SupportParticipantLedgerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_participant_grant_is_idempotent_and_revocation_fences_current_access(): void
    {
        $tickets = new SupportTicketLedger;
        $participants = new SupportParticipantLedger;
        $ticket = CanonicalIdentifier::generate();
        $participant = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $participants, $ticket, $participant, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000100', 'question', 'Participant ticket', 'Details.',
                'requester-100', 'account-100', 'organization-100', 'unit-100', 'provider-100', 'provider-100',
                'support-ticket-key-100', $actor, 'materialize participant ticket',
            );
            $arguments = [
                $participant, $ticket, 'participant-100', 'provider_agent', 'provider-100',
                'support.conversation', 'synthetic-membership:100', 'sensitive', 'support-participant-key-100', $actor,
                'grant support participant',
            ];
            $participants->add(...$arguments);
            $participants->add(...$arguments);
            self::assertSame('sensitive', $participants->assertCurrent(
                $participant, $ticket, 'participant-100', 'support.conversation',
            )['classification']);
            self::assertSame('synthetic-membership:100', $participants->assertCurrent(
                $participant, $ticket, 'participant-100', 'support.conversation',
            )['membership_evidence_reference']);
            $grantSnapshot = json_decode((string) DB::table('support_ticket_participant_history')
                ->where('participant_id', $participant->value)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('synthetic-membership:100', $grantSnapshot['membership_evidence_reference']);
            $participants->revoke($participant, 1, $actor, 'revoke participant access');
            $this->expectException(InvalidArgumentException::class);
            $participants->assertCurrent($participant, $ticket, 'participant-100', 'support.conversation');
        });
    }

    public function test_participant_cannot_be_added_to_a_terminal_ticket(): void
    {
        $tickets = new SupportTicketLedger;
        $participants = new SupportParticipantLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        $this->expectException(InvalidArgumentException::class);
        DB::transaction(function () use ($tickets, $participants, $ticket, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000101', 'question', 'Terminal participant ticket', 'Details.',
                'requester-101', 'account-101', 'organization-101', 'unit-101', 'provider-101', 'provider-101',
                'support-ticket-key-101', $actor, 'materialize terminal participant ticket',
            );
            $tickets->transition($ticket, 1, SupportTicketState::Rejected, $actor, 'reject ticket');
            $participants->add(
                CanonicalIdentifier::generate(), $ticket, 'participant-101', 'customer', 'account-101',
                'support.ticket', 'synthetic-membership:101', 'normal', 'support-participant-key-101', $actor, 'reject terminal participant',
            );
        });
    }

    public function test_unregistered_participant_role_is_rejected_before_persistence(): void
    {
        $tickets = new SupportTicketLedger;
        $participants = new SupportParticipantLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        $this->expectExceptionMessage('Support participant role is unavailable.');
        DB::transaction(function () use ($tickets, $participants, $ticket, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000105', 'question', 'Unregistered role ticket', 'Details.',
                'requester-105', 'account-105', 'organization-105', 'unit-105', 'provider-105', 'provider-105',
                'support-ticket-key-105', $actor, 'materialize role validation ticket',
            );
            $participants->add(
                CanonicalIdentifier::generate(), $ticket, 'participant-105', 'support_admin', 'account-105',
                'support.ticket', 'synthetic-membership:105', 'normal', 'support-participant-key-105', $actor,
                'reject unregistered participant role',
            );
        });
    }

    public function test_database_rejects_unregistered_participant_role_values(): void
    {
        $tickets = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::transaction(function () use ($tickets, $ticket, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000106', 'question', 'Database role constraint ticket', 'Details.',
                'requester-106', 'account-106', 'organization-106', 'unit-106', 'provider-106', 'provider-106',
                'support-ticket-key-106', $actor, 'materialize database role validation ticket',
            );
            $this->expectException(QueryException::class);
            DB::table('support_ticket_participants')->insert([
                'id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value,
                'participant_reference' => 'participant-106', 'participant_role' => 'support_admin',
                'scope_reference' => 'account-106', 'purpose' => 'support.ticket', 'classification' => 'normal',
                'granted_at' => now(), 'revoked_at' => null, 'revision' => 1,
                'idempotency_key' => 'support-participant-key-106', 'actor_reference' => $actor->value,
                'reason' => 'reject unregistered persisted participant role', 'updated_at' => now(),
            ]);
        });
    }
}
