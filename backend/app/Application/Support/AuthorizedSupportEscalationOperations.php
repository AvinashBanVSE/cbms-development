<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies central authority before an escalation is created or transitions state. */
final readonly class AuthorizedSupportEscalationOperations
{
    public function __construct(
        private SupportEscalationLedger $ledger,
        private AuthorityChangeGuard $authority,
        private SupportTicketLedger $tickets,
        private ExecutionTransaction $execution,
    ) {}

    public function create(
        CanonicalIdentifier $escalation,
        string $escalationReference,
        CanonicalIdentifier $sourceTicket,
        string $purpose,
        string $senderReference,
        string $receivingDeskReference,
        string $authorizedPayload,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $fingerprint = hash('sha256', json_encode([
            'escalation' => $escalation->value,
            'reference' => $escalationReference,
            'source_ticket' => $sourceTicket->value,
            'purpose' => $purpose,
            'sender' => $senderReference,
            'receiving_desk' => $receivingDeskReference,
            'payload' => $authorizedPayload,
            'actor' => $actor->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
        $this->execution->execute(
            'support', 'support.escalation.create', $sourceTicket->value, $idempotencyKey,
            $fingerprint, $actor->value,
            function (string $attempt) use (
                $escalation, $escalationReference, $sourceTicket, $purpose, $senderReference,
                $receivingDeskReference, $authorizedPayload, $idempotencyKey, $actor, $reason,
            ): ExecutionOutcome {
                $ticketSnapshot = $this->tickets->snapshot($sourceTicket);
                $this->authority->verify('support_escalations.create', $actor, [], [
                    'record_family' => 'support', 'record_type' => 'support_escalation',
                    'record_id' => $escalation->value, 'escalation_reference' => $escalationReference,
                    'source_ticket_id' => $sourceTicket->value, 'purpose' => $purpose,
                    'sender_reference' => $senderReference, 'receiving_desk_reference' => $receivingDeskReference,
                    'state' => SupportEscalationState::Pending->value, 'revision' => 1,
                ], $reason);
                $this->ledger->create(
                    $escalation, $escalationReference, $sourceTicket, $purpose, $senderReference,
                    $receivingDeskReference, $authorizedPayload, $idempotencyKey, $actor, $reason,
                );
                $this->execution->recordEvent(
                    $attempt,
                    SupportNotificationExecutionContracts::TICKET_ESCALATION,
                    'support',
                    [
                        'ticket_reference' => $ticketSnapshot['ticket_reference'],
                        'escalation_reference' => $escalationReference,
                        'state' => SupportEscalationState::Pending->value,
                        'support_scope_reference' => $ticketSnapshot['scope_reference'],
                    ],
                );

                return new ExecutionOutcome('created:'.$escalation->value, ['outcome' => 'pending']);
            },
        );
    }

    public function transition(
        CanonicalIdentifier $escalation,
        int $expectedRevision,
        SupportEscalationState $next,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($escalation, $expectedRevision, $next, $actor, $reason): int {
            $before = $this->ledger->snapshot($escalation);
            if (($before['revision'] ?? null) !== $expectedRevision) {
                throw new InvalidArgumentException('Support escalation is unavailable or stale.');
            }
            $this->authority->verify('support_escalations.transition', $actor, $before, [
                ...$before, 'state' => $next->value, 'revision' => $expectedRevision + 1,
            ], $reason);

            return $this->ledger->transition($escalation, $expectedRevision, $next, $actor, $reason);
        });
    }
}
