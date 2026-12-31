<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Closes only an unchanged, due resolution cycle through the canonical audited ticket ledger. */
final readonly class SupportResolutionAutoCloser
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private SupportResolutionReminderSchedule $schedule = new SupportResolutionReminderSchedule,
        private SupportTicketLedger $tickets = new SupportTicketLedger,
        private SupportResolutionClosureFence $closureFence = new SupportResolutionClosureFence,
    ) {}

    public function closeIfDue(
        CanonicalIdentifier $ticket,
        CarbonImmutable $now,
        CanonicalIdentifier $actor,
        string $reason,
    ): ?int {
        return DB::transaction(function () use ($ticket, $now, $actor, $reason): ?int {
            SecurityChangeFence::acquire();
            $row = DB::table('support_tickets')->where('id', $ticket->value)->lockForUpdate()->first([
                'state', 'revision',
            ]);
            if ($row === null || ! is_numeric($row->revision ?? null)) {
                throw new InvalidArgumentException('Support ticket is unavailable for automatic closure.');
            }
            if ($row->state !== SupportTicketState::Resolved->value) {
                return null;
            }

            $resolution = DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
                ->where('from_state', SupportTicketState::InProgress->value)
                ->where('to_state', SupportTicketState::Resolved->value)->orderByDesc('revision')
                ->first(['revision', 'recorded_at']);
            $latestRevision = DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
                ->orderByDesc('revision')->value('revision');
            $latestTransition = DB::table('support_ticket_history')->where('ticket_id', $ticket->value)
                ->whereNotNull('from_state')->whereColumn('from_state', '<>', 'to_state')
                ->orderByDesc('revision')->first(['revision', 'to_state']);
            if ($resolution === null || $latestTransition === null || ! is_numeric($resolution->revision ?? null)
                || ! is_numeric($latestRevision) || ! is_numeric($latestTransition->revision ?? null)
                || (int) $row->revision !== (int) $latestRevision
                || (int) $latestTransition->revision !== (int) $resolution->revision
                || $latestTransition->to_state !== SupportTicketState::Resolved->value
                || ! is_string($resolution->recorded_at ?? null)) {
                return null;
            }

            try {
                $resolvedAt = CarbonImmutable::parse($resolution->recorded_at)->utc();
                $currentTime = $now->utc();
            } catch (\Throwable $exception) {
                throw new InvalidArgumentException('Support resolution timestamp is unavailable.', previous: $exception);
            }
            if ($this->schedule->automaticClosureAt($resolvedAt)->greaterThan($currentTime)) {
                return null;
            }
            if ($this->closureFence->blocksAutomaticClosure($ticket)) {
                return null;
            }

            $before = $this->tickets->snapshot($ticket);
            if (($before['revision'] ?? null) !== (int) $row->revision
                || ($before['state'] ?? null) !== SupportTicketState::Resolved->value) {
                return null;
            }
            $this->authority->verify('support_tickets.transition', $actor, $before, [
                ...$before, 'state' => SupportTicketState::Closed->value,
                'revision' => (int) $row->revision + 1,
            ], $reason);

            return $this->tickets->transition(
                $ticket, (int) $row->revision, SupportTicketState::Closed, $actor, $reason,
            );
        }, 3);
    }
}
