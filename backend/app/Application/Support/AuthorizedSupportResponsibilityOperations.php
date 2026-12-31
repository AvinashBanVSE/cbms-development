<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Applies central authority and exact ticket binding before responsibility assignment or reassignment. */
final readonly class AuthorizedSupportResponsibilityOperations
{
    public function __construct(
        private SupportResponsibilityLedger $ledger,
        private SupportTicketLedger $tickets,
        private AuthorityChangeGuard $authority,
        private ExecutionTransaction $execution,
    ) {}

    public function assign(
        CanonicalIdentifier $responsibility,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        string $assignmentReference,
        string $deskReference,
        string $queueReference,
        ?string $agentReference,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $fingerprint = hash('sha256', json_encode([
            'responsibility' => $responsibility->value,
            'ticket' => $ticket->value,
            'ticket_revision' => $ticketRevision,
            'assignment_reference' => $assignmentReference,
            'desk_reference' => $deskReference,
            'queue_reference' => $queueReference,
            'agent_reference' => $agentReference,
            'actor' => $actor->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
        $outcome = $this->execution->execute(
            'support', 'support.ticket.assign', $ticket->value, $idempotencyKey,
            $fingerprint, $actor->value,
            function (string $attempt) use (
                $responsibility, $ticket, $ticketRevision, $assignmentReference, $deskReference,
                $queueReference, $agentReference, $idempotencyKey, $actor, $reason,
            ): ExecutionOutcome {
                $ticketSnapshot = $this->tickets->snapshot($ticket);
                if (($ticketSnapshot['revision'] ?? null) !== $ticketRevision) {
                    throw new InvalidArgumentException('Support ticket is unavailable or stale.');
                }
                $this->authority->verify('support_responsibility.assign', $actor, $ticketSnapshot, [
                    'record_family' => 'support', 'record_type' => 'support_ticket_responsibility',
                    'record_id' => $responsibility->value, 'ticket_id' => $ticket->value,
                    'ticket_revision' => $ticketRevision, 'assignment_reference' => $assignmentReference,
                    'desk_reference' => $deskReference, 'queue_reference' => $queueReference,
                    'agent_reference' => $agentReference,
                ], $reason);

                $assigned = $this->ledger->assign(
                    $responsibility, $ticket, $ticketRevision, $assignmentReference,
                    $deskReference, $queueReference, $agentReference, $idempotencyKey, $actor, $reason,
                );
                $this->execution->recordEvent(
                    $attempt,
                    SupportNotificationExecutionContracts::TICKET_ASSIGNMENT_CHANGED,
                    'support',
                    [
                        'ticket_reference' => $ticketSnapshot['ticket_reference'],
                        'assignment_reference' => $assignmentReference,
                        'support_scope_reference' => $ticketSnapshot['scope_reference'],
                    ],
                );

                return new ExecutionOutcome('assigned:'.$assigned->value, ['outcome' => 'assigned']);
            },
        );

        $prefix = 'assigned:';
        if (! str_starts_with($outcome, $prefix)) {
            throw new InvalidArgumentException('Support assignment outcome is unavailable.');
        }

        return CanonicalIdentifier::fromString(substr($outcome, strlen($prefix)));
    }
}
