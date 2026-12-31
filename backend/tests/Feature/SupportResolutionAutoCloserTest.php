<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Support\SupportResolutionAutoCloser;
use App\Application\Support\SupportResolutionAutoClosureRunner;
use App\Application\Support\SupportResolutionClosureFence;
use App\Application\Support\SupportResolutionLegalRestrictionReader;
use App\Application\Support\MajorIncidentLedger;
use App\Application\Support\SupportOperationalTicketLinkLedger;
use App\Application\Support\SupportTicketState;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class SupportResolutionAutoCloserTest extends TestCase
{
    use DatabaseTransactions;

    public function test_due_unchanged_resolution_closes_through_the_canonical_ledger(): void
    {
        [$ticket, $actor, $resolvedAt] = $this->resolvedTicket('SUP-AUTO-CLOSE-001');
        $guard = new class implements AuthorityChangeGuard
        {
            /** @var list<string> */
            public array $operations = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->operations[] = $operation;
                if (($before['record_type'] ?? null) !== 'support_ticket'
                    || ($before['state'] ?? null) !== SupportTicketState::Resolved->value
                    || ($after['state'] ?? null) !== SupportTicketState::Closed->value) {
                    throw new InvalidArgumentException('Automatic closure authority binding is unavailable.');
                }
            }
        };

        $revision = $this->closer($guard)->closeIfDue(
            $ticket, $resolvedAt->addDays(7), $actor, 'close due support resolution',
        );

        self::assertSame(['support_tickets.transition'], $guard->operations);
        self::assertSame(3, $revision);
        self::assertSame(SupportTicketState::Closed->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
        self::assertSame(SupportTicketState::Closed->value,
            DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
                ->orderByDesc('revision')->value('to_state'));
    }

    public function test_early_or_reopened_resolution_is_not_closed(): void
    {
        [$ticket, $actor, $resolvedAt] = $this->resolvedTicket('SUP-AUTO-CLOSE-002');
        $closer = $this->closer();

        self::assertNull($closer->closeIfDue($ticket, $resolvedAt->addDays(6), $actor,
            'do not close early'));
        DB::table('support_tickets')->where('id', $ticket->value)->update([
            'state' => SupportTicketState::InProgress->value, 'revision' => 3,
        ]);
        DB::table('support_ticket_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value, 'revision' => 3,
            'from_state' => SupportTicketState::Resolved->value, 'to_state' => SupportTicketState::InProgress->value,
            'actor_reference' => $actor->value, 'reason' => 'reopen after customer objection', 'snapshot' => '{}',
            'recorded_at' => $resolvedAt->addDays(6),
        ]);

        self::assertNull($closer->closeIfDue($ticket, $resolvedAt->addDays(8), $actor,
            'do not close reopened ticket'));
        self::assertSame(SupportTicketState::InProgress->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    public function test_same_state_revision_does_not_extend_the_resolution_closure_deadline(): void
    {
        [$ticket, $actor, $resolvedAt] = $this->resolvedTicket('SUP-AUTO-CLOSE-TRIAGE');
        DB::table('support_tickets')->where('id', $ticket->value)->update([
            'revision' => 3, 'updated_at' => $resolvedAt->addDay(),
        ]);
        DB::table('support_ticket_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value, 'revision' => 3,
            'from_state' => SupportTicketState::Resolved->value,
            'to_state' => SupportTicketState::Resolved->value, 'actor_reference' => $actor->value,
            'reason' => 'record permitted same-state triage revision', 'snapshot' => '{}',
            'recorded_at' => $resolvedAt->addDay(),
        ]);

        self::assertSame(4, $this->closer()->closeIfDue(
            $ticket, $resolvedAt->addDays(7), $actor, 'close from original resolution deadline',
        ));
        self::assertSame(SupportTicketState::Closed->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    public function test_active_independent_complaint_review_fences_automatic_closure(): void
    {
        [$ticket, $actor, $resolvedAt] = $this->resolvedTicket('SUP-AUTO-CLOSE-COMPLAINT', 'complaint');
        DB::table('support_complaint_reviews')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value,
            'complaint_reference' => 'complaint-auto-close-001', 'complaint_kind' => 'service_concern',
            'restricted_queue_reference' => 'restricted-queue', 'reviewer_reference' => 'independent-reviewer',
            'accused_actor_reference' => 'accused-actor', 'conflict_fence_reference' => 'conflict-fence',
            'disclosure_scope_reference' => 'disclosure-scope', 'review_purpose' => 'independent-review',
            'independent_authority_reference' => 'authority-reference',
            'idempotency_key' => 'complaint-review-auto-close-001', 'actor_reference' => $actor->value,
            'reason' => 'active complaint review', 'created_at' => $resolvedAt,
        ]);

        self::assertNull($this->closer()->closeIfDue(
            $ticket, $resolvedAt->addDays(7), $actor, 'must remain open during complaint review',
        ));
        self::assertSame(SupportTicketState::Resolved->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    public function test_active_linked_major_incident_fences_automatic_closure(): void
    {
        [$ticket, $actor, $resolvedAt] = $this->resolvedTicket('SUP-AUTO-CLOSE-INCIDENT');
        $incident = CanonicalIdentifier::generate();
        DB::transaction(function () use ($ticket, $actor, $incident): void {
            (new MajorIncidentLedger)->materializeReported(
                $incident, 'incident-auto-close-001', 'scope-reference', 'P2',
                'Active linked investigation', 'Investigation is under way', $actor,
                'incident-auto-close-001', $actor, 'record active linked investigation',
            );
            (new SupportOperationalTicketLinkLedger)->linkMajorIncident(
                CanonicalIdentifier::generate(), $ticket, 2, $incident,
                'ticket-incident-auto-close-001', $actor, 'link ticket to active investigation',
            );
        });

        self::assertNull($this->closer()->closeIfDue(
            $ticket, $resolvedAt->addDays(7), $actor, 'must remain open during investigation',
        ));
        self::assertSame(SupportTicketState::Resolved->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    public function test_central_authority_rejection_keeps_due_ticket_resolved(): void
    {
        [$ticket, $actor, $resolvedAt] = $this->resolvedTicket('SUP-AUTO-CLOSE-DENIED');
        $guard = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                throw new InvalidArgumentException('Automatic closure authority is unavailable.');
            }
        };
        try {
            $this->closer($guard)->closeIfDue(
                $ticket, $resolvedAt->addDays(7), $actor, 'reject unauthorized automatic closure',
            );
            self::fail('The central authority guard must reject this closure.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Automatic closure authority is unavailable.', $exception->getMessage());
        }
        self::assertSame(SupportTicketState::Resolved->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    public function test_scheduler_runner_pages_due_candidates_and_closes_only_expired_resolution_cycles(): void
    {
        [$dueTicket, $actor, $resolvedAt] = $this->resolvedTicket('SUP-AUTO-CLOSE-RUNNER-DUE');
        [$secondDueTicket] = $this->resolvedTicket('SUP-AUTO-CLOSE-RUNNER-DUE-SECOND');
        [$futureTicket] = $this->resolvedTicket('SUP-AUTO-CLOSE-RUNNER-FUTURE');
        DB::table('support_ticket_history')->where('ticket_id', $futureTicket->value)
            ->where('revision', 2)->update(['recorded_at' => $resolvedAt->addDay()]);
        $runner = new SupportResolutionAutoClosureRunner($this->closer());

        self::assertSame(2, $runner->run(
            $resolvedAt->addDays(7), $actor, 'run scheduled support resolution closure', 1,
        ));
        self::assertSame(SupportTicketState::Closed->value,
            DB::table('support_tickets')->where('id', $dueTicket->value)->value('state'));
        self::assertSame(SupportTicketState::Resolved->value,
            DB::table('support_tickets')->where('id', $futureTicket->value)->value('state'));
        self::assertSame(SupportTicketState::Closed->value,
            DB::table('support_tickets')->where('id', $secondDueTicket->value)->value('state'));
    }

    public function test_scheduler_runner_rejects_invalid_batch_bounds_and_reason(): void
    {
        $runner = new SupportResolutionAutoClosureRunner($this->closer());

        foreach ([[0, 'valid reason'], [1001, 'valid reason'], [1, "invalid\nreason"]] as [$size, $reason]) {
            try {
                $runner->run(CarbonImmutable::parse('2027-01-09T10:00:00Z'), CanonicalIdentifier::generate(),
                    $reason, $size);
                self::fail('Invalid automatic closure run parameters were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support automatic closure run is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_automatic_closure_fails_closed_without_authoritative_legal_restriction_facts(): void
    {
        [$ticket, $actor, $resolvedAt] = $this->resolvedTicket('SUP-AUTO-CLOSE-LEGAL-UNKNOWN');

        try {
            (new SupportResolutionAutoCloser($this->allowChanges(), closureFence: new SupportResolutionClosureFence))
                ->closeIfDue($ticket, $resolvedAt->addDays(7), $actor, 'reject unknown legal restriction state');
            self::fail('Automatic closure proceeded without authoritative legal restriction facts.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support legal restriction authority is unavailable.', $exception->getMessage());
        }
        self::assertSame(SupportTicketState::Resolved->value,
            DB::table('support_tickets')->where('id', $ticket->value)->value('state'));
    }

    private function closer(?AuthorityChangeGuard $guard = null): SupportResolutionAutoCloser
    {
        $guard ??= new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void {}
        };

        return new SupportResolutionAutoCloser($guard, closureFence: new SupportResolutionClosureFence(
            new class implements SupportResolutionLegalRestrictionReader
            {
                public function assertNoActiveRestriction(CanonicalIdentifier $ticket): void {}
            },
        ));
    }

    private function allowChanges(): AuthorityChangeGuard
    {
        return new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void {}
        };
    }

    /** @return array{0:CanonicalIdentifier,1:CanonicalIdentifier,2:CarbonImmutable} */
    private function resolvedTicket(string $reference, string $type = 'service_request'): array
    {
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $resolvedAt = CarbonImmutable::parse('2027-01-01T10:00:00Z');
        DB::table('support_tickets')->insert([
            'id' => $ticket->value, 'ticket_reference' => $reference, 'ticket_type' => $type,
            'subject' => 'Automatic closure', 'description' => 'Automatic closure description',
            'requester_reference' => 'requester-reference', 'account_context_reference' => 'account-context',
            'scope_reference' => 'support-scope', 'affected_entity_reference' => 'affected-entity',
            'original_provider_reference' => 'provider-reference', 'current_provider_reference' => 'provider-reference',
            'state' => SupportTicketState::Resolved->value, 'revision' => 2,
            'idempotency_key' => 'support-auto-close-'.$reference, 'actor_reference' => $actor->value,
            'reason' => 'record resolved support ticket', 'created_at' => $resolvedAt->subDay(),
            'updated_at' => $resolvedAt,
        ]);
        DB::table('support_ticket_history')->insert([
            ['id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value, 'revision' => 1,
                'from_state' => null, 'to_state' => SupportTicketState::Submitted->value,
                'actor_reference' => $actor->value, 'reason' => 'record submitted support ticket', 'snapshot' => '{}',
                'recorded_at' => $resolvedAt->subDay()],
            ['id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value, 'revision' => 2,
                'from_state' => SupportTicketState::InProgress->value, 'to_state' => SupportTicketState::Resolved->value,
                'actor_reference' => $actor->value, 'reason' => 'record resolved support ticket', 'snapshot' => '{}',
                'recorded_at' => $resolvedAt],
        ]);

        return [$ticket, $actor, $resolvedAt];
    }
}
