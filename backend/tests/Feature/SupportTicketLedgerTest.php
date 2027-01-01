<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Support\SupportTicketImpact;
use App\Application\Support\SupportTicketLedger;
use App\Application\Support\SupportTicketContext;
use App\Application\Support\SupportTicketState;
use App\Application\Support\SupportTicketTriageAssessment;
use App\Application\Support\SupportTicketUrgency;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class SupportTicketLedgerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_ticket_materialization_binds_exact_context_and_is_idempotent(): void
    {
        $ledger = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $arguments = [
            $ticket, 'TKT-000001', 'incident', 'Cannot access portal', 'Portal access is unavailable.',
            'requester-1', 'account-1', 'organization-1', 'shop-1', 'provider-1', 'provider-1',
            'support-ticket-key-1', $actor, 'materialize support ticket',
        ];

        DB::transaction(function () use ($ledger, $arguments, $ticket): void {
            $ledger->materializeSubmitted(...$arguments);
            $ledger->materializeSubmitted(...$arguments);

            $row = DB::table('support_tickets')->where('id', $ticket->value)->first();
            if ($row === null) {
                throw new InvalidArgumentException('Support ticket row is unavailable.');
            }
            self::assertSame('submitted', DatabaseRow::string($row, 'state'));
            self::assertSame('organization-1', DatabaseRow::string($row, 'scope_reference'));
            self::assertSame('shop-1', DatabaseRow::string($row, 'affected_entity_reference'));
            self::assertSame(SupportTicketContext::Customer->value,
                DatabaseRow::string($row, 'support_context_kind'));
            self::assertSame(1, DatabaseRow::integer($row, 'revision'));
            self::assertSame(1, DB::table('support_ticket_history')->where('ticket_id', $ticket->value)->count());
            $snapshot = json_decode((string) DB::table('support_ticket_history')
                ->where('ticket_id', $ticket->value)->value('snapshot'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(SupportTicketContext::Customer->value, $snapshot['support_context_kind']);
        });
    }

    public function test_ticket_context_is_immutable_across_idempotent_replay_and_history(): void
    {
        $ledger = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $ticket, $actor): void {
            $arguments = [
                $ticket, 'TKT-CONTEXT-1', 'question', 'Provider question', 'Request provider assistance.',
                'provider-requester', 'provider-account', 'provider-scope', 'provider-entity',
                'provider-owner', 'main-portal', 'support-context-key-1', $actor, 'record provider context',
            ];
            $ledger->materializeSubmitted(...[...$arguments, null, null, null, null,
                SupportTicketContext::Provider]);
            $ledger->materializeSubmitted(...[...$arguments, null, null, null, null,
                SupportTicketContext::Provider]);
            $ledger->transition($ticket, 1, SupportTicketState::InProgress, $actor, 'start provider ticket');

            self::assertSame(SupportTicketContext::Provider->value,
                DB::table('support_tickets')->where('id', $ticket->value)->value('support_context_kind'));
            foreach (DB::table('support_ticket_history')->where('ticket_id', $ticket->value)->orderBy('revision')->get()
                as $history) {
                $snapshot = json_decode((string) $history->snapshot, true, flags: JSON_THROW_ON_ERROR);
                self::assertSame(SupportTicketContext::Provider->value, $snapshot['support_context_kind']);
            }

            try {
                $ledger->materializeSubmitted(...$arguments);
                self::fail('A replay rebound a provider ticket to customer context.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support ticket idempotency binding conflicts.', $exception->getMessage());
            }
        });
    }

    public function test_ticket_idempotency_conflict_and_invalid_transition_are_rejected(): void
    {
        $ledger = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        $this->expectException(InvalidArgumentException::class);
        DB::transaction(function () use ($ledger, $ticket, $actor): void {
            $ledger->materializeSubmitted(
                $ticket, 'TKT-000002', 'question', 'Question', 'Need assistance.',
                'requester-2', 'account-2', 'organization-2', 'unit-2', 'provider-2', 'provider-2',
                'support-ticket-key-2', $actor, 'materialize second support ticket',
            );
            $ledger->materializeSubmitted(
                CanonicalIdentifier::generate(), 'TKT-000003', 'question', 'Different', 'Different content.',
                'requester-2', 'account-2', 'organization-2', 'unit-2', 'provider-2', 'provider-2',
                'support-ticket-key-2', $actor, 'reject conflicting ticket replay',
            );
        });
    }

    public function test_create_replay_uses_original_triage_snapshot_after_ticket_reassessment(): void
    {
        $ledger = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $arguments = [
            $ticket, 'TKT-000006', 'incident', 'Portal outage', 'Portal requests are failing.',
            'requester-6', 'account-6', 'organization-6', 'unit-6', 'provider-6', 'provider-6',
            'support-ticket-key-6', $actor, 'materialize initial support ticket',
            SupportTicketImpact::Low, SupportTicketUrgency::Low,
        ];

        DB::transaction(function () use ($ledger, $arguments, $ticket, $actor): void {
            $ledger->materializeSubmitted(...$arguments);
            $ledger->assessTriage(
                $ticket, 1,
                SupportTicketTriageAssessment::fromReported(SupportTicketImpact::High, SupportTicketUrgency::High),
                $actor, 'reassess support incident',
            );
            $ledger->materializeSubmitted(...$arguments);

            $row = DB::table('support_tickets')->where('id', $ticket->value)->first();
            self::assertNotNull($row);
            self::assertSame(2, DatabaseRow::integer($row, 'revision'));
            self::assertSame(2, DB::table('support_ticket_history')->where('ticket_id', $ticket->value)->count());

            $conflicting = $arguments;
            $conflicting[14] = SupportTicketUrgency::High;
            try {
                $ledger->materializeSubmitted(...$conflicting);
                self::fail('A replay with different original triage inputs was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support ticket idempotency binding conflicts.', $exception->getMessage());
            }
        });
    }

    public function test_ticket_transitions_use_expected_revision_and_append_history(): void
    {
        $ledger = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $ticket, $actor): void {
            $ledger->materializeSubmitted(
                $ticket, 'TKT-000004', 'service_request', 'Request', 'Need a service.',
                'requester-4', 'account-4', 'organization-4', 'unit-4', 'provider-4', 'provider-4',
                'support-ticket-key-4', $actor, 'materialize lifecycle ticket',
            );
            self::assertSame(2, $ledger->transition(
                $ticket, 1, SupportTicketState::InProgress, $actor, 'triage support ticket',
            ));
            self::assertSame(3, $ledger->transition(
                $ticket, 2, SupportTicketState::Resolved, $actor, 'resolve support ticket',
            ));
            self::assertSame(4, $ledger->transition(
                $ticket, 3, SupportTicketState::Closed, $actor, 'close support ticket',
            ));
            self::assertSame('closed', DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
            self::assertSame(4, DB::table('support_ticket_history')->where('ticket_id', $ticket->value)->count());
        });
    }

    public function test_ticket_mutations_reject_control_characters_in_reason_before_state_or_history_changes(): void
    {
        $ledger = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();

        DB::transaction(function () use ($ledger, $ticket, $actor): void {
            $ledger->materializeSubmitted(
                $ticket, 'TKT-000005', 'service_request', 'Request', 'Need a service.',
                'requester-5', 'account-5', 'organization-5', 'unit-5', 'provider-5', 'provider-5',
                'support-ticket-key-5', $actor, 'materialize control validation ticket',
            );

            foreach (["line\nbreak", "line\rbreak", "nul\0byte"] as $reason) {
                try {
                    $ledger->transition($ticket, 1, SupportTicketState::InProgress, $actor, $reason);
                    self::fail('A control character was accepted in a support ticket operation reason.');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame('Support ticket operation reason is invalid.', $exception->getMessage());
                }
            }

            self::assertSame('submitted', DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
            self::assertSame(1, DB::table('support_ticket_history')->where('ticket_id', $ticket->value)->count());
        });
    }
}
