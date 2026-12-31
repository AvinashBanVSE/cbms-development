<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\NotificationTimingLedger;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;

/** Materializes approved resolution reminders without dispatching, closing, or changing support state. */
final readonly class SupportResolutionReminderMaterializer
{
    public function __construct(
        private SupportResolutionReminderCandidateReader $candidates,
        private NotificationTimingLedger $timing,
        private AuthorityChangeGuard $authority,
    ) {}

    /** @return list<array{day:int,occurrence:string,idempotency_key:string,materialized:bool}> */
    public function materialize(
        CanonicalIdentifier $ticket,
        CanonicalIdentifier $policyVersion,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        return DB::transaction(function () use ($ticket, $policyVersion, $actor, $reason): array {
            SecurityChangeFence::acquire();
            $result = [];
            foreach ($this->candidates->scheduled($ticket) as $candidate) {
                $ticketFacts = [
                    'record_family' => 'support',
                    'record_type' => 'support_ticket',
                    'record_id' => $ticket->value,
                    'scope_reference' => $candidate['scope_reference'],
                    'state' => SupportTicketState::Resolved->value,
                    'revision' => $candidate['ticket_revision'],
                ];
                $this->authority->verify('support_resolution_reminders.materialize', $actor, $ticketFacts, [
                    ...$ticketFacts,
                    'resolution_revision' => $candidate['resolution_revision'],
                    'reminder_day' => $candidate['day'],
                    'scheduled_for' => $candidate['due_at']->toIso8601String(),
                    'valid_until' => $candidate['valid_until']->toIso8601String(),
                    'policy_version_reference' => $policyVersion->value,
                    'idempotency_key' => $candidate['idempotency_key'],
                ], $reason);
                $existing = DB::table('communication_notification_schedule_occurrences')
                    ->where('idempotency_key', $candidate['idempotency_key'])->lockForUpdate()->first(['id']);
                $occurrence = $existing === null
                    ? CanonicalIdentifier::generate()
                    : CanonicalIdentifier::fromString(DatabaseRow::string($existing, 'id'));
                $wasMaterialized = $existing !== null;

                $this->timing->materializeOccurrence(
                    $occurrence, $policyVersion, $candidate['idempotency_key'], $candidate['due_at'],
                    $candidate['valid_until'], $actor, $reason,
                );
                $result[] = [
                    'day' => $candidate['day'], 'occurrence' => $occurrence->value,
                    'idempotency_key' => $candidate['idempotency_key'], 'materialized' => $wasMaterialized,
                ];
            }

            return $result;
        }, 3);
    }
}
