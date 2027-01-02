<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use InvalidArgumentException;
use JsonException;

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
        $payloadFingerprint = $this->payloadFingerprint($authorizedPayload);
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
                $receivingDeskReference, $authorizedPayload, $payloadFingerprint, $idempotencyKey, $actor, $reason,
            ): ExecutionOutcome {
                SecurityChangeFence::acquire();
                $ticketSnapshot = $this->tickets->snapshot($sourceTicket);
                $this->authority->verify('support_escalations.create', $actor, $ticketSnapshot, [
                    'record_family' => 'support', 'record_type' => 'support_escalation',
                    'record_id' => $escalation->value, 'escalation_reference' => $escalationReference,
                    'source_ticket_id' => $sourceTicket->value, 'purpose' => $purpose,
                    'sender_reference' => $senderReference, 'receiving_desk_reference' => $receivingDeskReference,
                    'authorized_payload_fingerprint' => $payloadFingerprint,
                    'state' => SupportEscalationState::Pending->value, 'revision' => 1,
                ], $reason);
                $this->ledger->create(
                    $escalation, $escalationReference, $sourceTicket, $purpose, $senderReference,
                    $receivingDeskReference, $authorizedPayload, $idempotencyKey, $actor, $reason,
                );
                SupportNotificationExecutionContracts::record($this->execution,
                    $attempt,
                    SupportNotificationExecutionContracts::TICKET_ESCALATION, [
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

    private function payloadFingerprint(string $payload): string
    {
        try {
            $decoded = json_decode($payload, false, 512, JSON_THROW_ON_ERROR);
            if (! is_object($decoded)) {
                throw new InvalidArgumentException('Support escalation payload must be an object.');
            }
            $canonical = json_encode($decoded, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Support escalation payload is unavailable.', previous: $exception);
        }

        return hash('sha256', $canonical);
    }

    public function transition(
        CanonicalIdentifier $escalation,
        int $expectedRevision,
        SupportEscalationState $next,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $idempotencyKey = 'support-escalation-transition:'.$escalation->value.':'.$expectedRevision;
        $fingerprint = hash('sha256', json_encode([
            'escalation' => $escalation->value,
            'revision' => $expectedRevision,
            'next' => $next->value,
            'actor' => $actor->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));

        $outcome = $this->execution->execute(
            'support', 'support.escalation.transition', $escalation->value, $idempotencyKey,
            $fingerprint, $actor->value,
            function (string $attempt) use ($escalation, $expectedRevision, $next, $actor, $reason): ExecutionOutcome {
                SecurityChangeFence::acquire();
                $before = $this->ledger->snapshot($escalation);
                if (($before['revision'] ?? null) !== $expectedRevision) {
                    throw new InvalidArgumentException('Support escalation is unavailable or stale.');
                }
                $sourceTicketId = $before['source_ticket_id'] ?? null;
                if (! is_string($sourceTicketId)) {
                    throw new InvalidArgumentException('Support escalation is unavailable or stale.');
                }
                $ticketSnapshot = $this->tickets->snapshot(CanonicalIdentifier::fromString($sourceTicketId));
                $boundBefore = [...$before, 'source_ticket_context' => $ticketSnapshot];
                $this->authority->verify('support_escalations.transition', $actor, $boundBefore, [
                    ...$boundBefore, 'state' => $next->value, 'revision' => $expectedRevision + 1,
                ], $reason);
                $revision = $this->ledger->transition($escalation, $expectedRevision, $next, $actor, $reason);
                SupportNotificationExecutionContracts::record($this->execution,
                    $attempt,
                    SupportNotificationExecutionContracts::TICKET_ESCALATION, [
                        'ticket_reference' => $ticketSnapshot['ticket_reference'],
                        'escalation_reference' => $before['escalation_reference'],
                        'state' => $next->value,
                        'support_scope_reference' => $ticketSnapshot['scope_reference'],
                    ],
                );

                return new ExecutionOutcome('revision:'.$revision, ['outcome' => 'transitioned', 'revision' => $revision]);
            },
        );

        if (preg_match('/^revision:([1-9][0-9]*)$/D', $outcome, $matches) !== 1) {
            throw new InvalidArgumentException('Support escalation outcome is unavailable.');
        }

        return (int) $matches[1];
    }
}
