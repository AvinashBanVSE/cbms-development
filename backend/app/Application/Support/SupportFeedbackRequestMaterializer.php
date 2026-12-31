<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\NotificationTimingLedger;
use App\Application\Communication\SupportNotificationEventOccurrenceProjector;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Materializes one eligible feedback request without dispatching or mutating support state. */
final readonly class SupportFeedbackRequestMaterializer
{
    public function __construct(
        private SupportFeedbackRequestCandidateReader $candidates,
        private NotificationTimingLedger $timing,
        private SupportNotificationEventOccurrenceProjector $events,
        private AuthorityChangeGuard $authority,
    ) {}

    /** @return array{ticket:string,closed_revision:int,closed_at:CarbonImmutable,occurrence:string,idempotency_key:string,materialized:bool}|null */
    public function materialize(
        CanonicalIdentifier $ticket,
        CanonicalIdentifier $policyVersion,
        CanonicalIdentifier $actor,
        string $reason,
    ): ?array {
        return DB::transaction(function () use ($ticket, $policyVersion, $actor, $reason): ?array {
            SecurityChangeFence::acquire();
            $candidate = $this->candidates->eligible($ticket);
            if ($candidate === null) {
                return null;
            }

            $ticketFacts = [
                'record_family' => 'support',
                'record_type' => 'support_ticket',
                'record_id' => $ticket->value,
                'scope_reference' => $candidate['scope_reference'],
                'state' => SupportTicketState::Closed->value,
                'revision' => $candidate['ticket_revision'],
            ];
            $this->authority->verify('support_feedback_requests.materialize', $actor, $ticketFacts, [
                ...$ticketFacts,
                'closed_revision' => $candidate['closed_revision'],
                'closed_at' => $candidate['closed_at']->toIso8601String(),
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
                $occurrence, $policyVersion, $candidate['idempotency_key'], $candidate['closed_at'],
                null, $actor, $reason,
            );
            $this->events->projectFeedbackRequest($occurrence, $ticket, $actor, $reason);

            return [
                'ticket' => $candidate['ticket'], 'closed_revision' => $candidate['closed_revision'],
                'closed_at' => $candidate['closed_at'], 'occurrence' => $occurrence->value,
                'idempotency_key' => $candidate['idempotency_key'], 'materialized' => $wasMaterialized,
            ];
        }, 3);
    }
}
