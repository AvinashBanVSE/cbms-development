<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Resolves an exact current or event-time Support responsibility and its assigned provider account. */
final readonly class DatabaseNotificationAssignmentRecipientEligibilityReader implements NotificationAssignmentRecipientEligibilityReader
{
    public function __construct(private NotificationSpecificUserEligibilityReader $accounts) {}

    public function currentEligibleAssignees(
        string $assignmentReference,
        int $assignmentVersion,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): array {
        if ($context !== 'support.ticket' || $assignmentVersion < 1
            || ! in_array($eventTimeBasis, ['event', 'current_authorized'], true)
            || ($eventTimeBasis === 'event' && $occurredAt === null)
            || $assignmentReference === '' || trim($assignmentReference) !== $assignmentReference
            || mb_strlen($assignmentReference) > 80
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            return [];
        }
        try {
            $ticket = CanonicalIdentifier::fromString($contextReference);
        } catch (\InvalidArgumentException) {
            return [];
        }
        $query = DB::table('support_ticket_responsibilities as responsibility')
            ->join('support_tickets as ticket', 'ticket.id', '=', 'responsibility.ticket_id')
            ->where('responsibility.assignment_reference', $assignmentReference)
            ->where('responsibility.ticket_revision', $assignmentVersion)
            ->where('responsibility.ticket_id', $ticket->value);
        if ($eventTimeBasis === 'event') {
            $query->where('responsibility.started_at', '<=', $occurredAt)
                ->where(static function ($interval) use ($occurredAt): void {
                    $interval->whereNull('responsibility.ended_at')
                        ->orWhere('responsibility.ended_at', '>', $occurredAt);
                });
        } else {
            $query->whereNull('responsibility.ended_at');
        }
        $row = $query->first([
                'responsibility.id', 'responsibility.agent_reference', 'responsibility.started_at',
                'responsibility.ended_at', 'responsibility.ticket_revision', 'ticket.id as ticket_id',
                'ticket.current_provider_reference',
            ]);
        if ($row === null || DatabaseRow::nullableString($row, 'agent_reference') === null) {
            return [];
        }
        $agent = DatabaseRow::string($row, 'agent_reference');
        $provider = DatabaseRow::string($row, 'current_provider_reference');
        $accountCandidate = $this->accounts->eligibleCandidate(
            $agent, 'provider', $provider, $purpose, 'current_authorized', null,
        );
        if ($accountCandidate === null || $accountCandidate->reference !== $agent
            || $accountCandidate->context !== 'provider' || $accountCandidate->contextReference !== $provider) {
            return [];
        }
        $evidence = 'notification-assignment.sha256:'.hash('sha256', implode("\0", [
            DatabaseRow::string($row, 'id'), $assignmentReference, (string) $assignmentVersion,
            $ticket->value, DatabaseRow::string($row, 'started_at'),
            DatabaseRow::nullableString($row, 'ended_at') ?? '', $eventTimeBasis,
            $occurredAt?->utc()->format('Y-m-d\\TH:i:s.uP') ?? '',
            $agent, $provider, $accountCandidate->eligibilityEvidenceReference,
        ]));
        $candidate = new NotificationRecipientCandidate($agent, $context, $ticket->value, $evidence);

        return [new NotificationAssignmentRecipientEligibilityEvidence(
            $candidate, $assignmentReference, $assignmentVersion, $context, $ticket->value, $evidence,
        )];
    }
}
