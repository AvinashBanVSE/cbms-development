<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use InvalidArgumentException;

/** Applies central authority and exact Support record binding before durable ticket mutation. */
final readonly class AuthorizedSupportTicketOperations
{
    private SupportResponsibilityLedger $responsibilities;

    private SupportTicketRoutingResolver $routing;

    public function __construct(
        private SupportTicketLedger $ledger,
        private AuthorityChangeGuard $authority,
        private ExecutionTransaction $execution,
        ?SupportResponsibilityLedger $responsibilities = null,
        ?SupportTicketRoutingResolver $routing = null,
    ) {
        $this->responsibilities = $responsibilities ?? new SupportResponsibilityLedger;
        $this->routing = $routing ?? new DatabaseSupportTicketRoutingResolver;
    }

    public function create(
        CanonicalIdentifier $ticket,
        string $ticketReference,
        string $ticketType,
        string $subject,
        string $description,
        string $requesterReference,
        string $accountContextReference,
        string $scopeReference,
        string $affectedEntityReference,
        string $originalProviderReference,
        string $currentProviderReference,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
        ?SupportTicketImpact $reportedImpact = null,
        ?SupportTicketUrgency $reportedUrgency = null,
    ): void {
        $fingerprint = hash('sha256', json_encode([
            'ticket' => $ticket->value,
            'ticket_reference' => $ticketReference,
            'ticket_type' => $ticketType,
            'subject' => $subject,
            'description' => $description,
            'requester_reference' => $requesterReference,
            'account_context_reference' => $accountContextReference,
            'scope_reference' => $scopeReference,
            'affected_entity_reference' => $affectedEntityReference,
            'original_provider_reference' => $originalProviderReference,
            'current_provider_reference' => $currentProviderReference,
            'reported_impact' => $reportedImpact?->value,
            'reported_urgency' => $reportedUrgency?->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));

        $this->execution->execute(
            'support', 'support.ticket.submit', $ticket->value, $idempotencyKey,
            $fingerprint, $actor->value,
            function (string $attempt) use (
                $ticket, $ticketReference, $ticketType, $subject, $description, $requesterReference,
                $accountContextReference, $scopeReference, $affectedEntityReference,
                $originalProviderReference, $currentProviderReference, $idempotencyKey, $actor, $reason,
                $reportedImpact, $reportedUrgency,
            ): ExecutionOutcome {
                SecurityChangeFence::acquire();
                $routing = $this->routing->resolve(
                    $requesterReference, $accountContextReference, $scopeReference, $affectedEntityReference,
                );
                if ($routing->requesterReference !== $requesterReference
                    || $routing->accountContextReference !== $accountContextReference
                    || $routing->scopeReference !== $scopeReference
                    || $routing->affectedEntityReference !== $affectedEntityReference
                    || ($routing->originalProviderReference ?? $routing->providerReference) !== $originalProviderReference
                    || $routing->providerReference !== $currentProviderReference) {
                    throw new InvalidArgumentException('Support ticket routing evidence is unavailable.');
                }
                $this->authority->verify('support_tickets.create', $actor, [], [
                    'record_family' => 'support', 'record_type' => 'support_ticket', 'record_id' => $ticket->value,
                    'ticket_reference' => $ticketReference, 'ticket_type' => $ticketType,
                    'support_context_kind' => $routing->ticketContext->value,
                    'requester_reference' => $requesterReference,
                    'requester_eligibility_evidence_reference' => $routing->requesterEligibilityEvidenceReference,
                    'account_context_reference' => $accountContextReference,
                    'scope_reference' => $scopeReference,
                    'affected_entity_reference' => $affectedEntityReference,
                    'original_provider_reference' => $originalProviderReference,
                    'current_provider_reference' => $currentProviderReference,
                    'provider_relationship_version' => $routing->providerRelationshipVersion,
                    'impact' => $reportedImpact?->value, 'urgency' => $reportedUrgency?->value,
                    'priority' => SupportTicketPriority::P3->value,
                    'state' => SupportTicketState::Submitted->value,
                    'revision' => 1,
                ], $reason);
                $this->ledger->materializeSubmitted(
                    $ticket, $ticketReference, $ticketType, $subject, $description, $requesterReference,
                    $accountContextReference, $scopeReference, $affectedEntityReference,
                    $originalProviderReference, $currentProviderReference, $idempotencyKey, $actor, $reason,
                    $reportedImpact, $reportedUrgency, $routing->providerRelationshipVersion,
                    $routing->requesterEligibilityEvidenceReference,
                    $routing->ticketContext,
                );
                SupportNotificationExecutionContracts::record($this->execution,
                    $attempt,
                    SupportNotificationExecutionContracts::TICKET_SUBMITTED, [
                        'ticket_reference' => $ticketReference,
                        'state' => SupportTicketState::Submitted->value,
                        'support_scope_reference' => $scopeReference,
                    ],
                );

                return new ExecutionOutcome('submitted:'.$ticket->value, [
                    'outcome' => SupportTicketState::Submitted->value,
                ]);
            },
        );
    }

    public function transition(
        CanonicalIdentifier $ticket,
        int $expectedRevision,
        SupportTicketState $next,
        CanonicalIdentifier $actor,
        string $reason,
        ?string $customerWaitAction = null,
    ): int {
        $fingerprint = hash('sha256', json_encode([
            'ticket' => $ticket->value,
            'expected_revision' => $expectedRevision,
            'next_state' => $next->value,
            'actor' => $actor->value,
            'reason' => $reason,
            'customer_wait_action' => $customerWaitAction,
        ], JSON_THROW_ON_ERROR));
        $requestKey = hash('sha256', json_encode([
            'support.ticket.transition', $ticket->value, $expectedRevision, $next->value,
        ], JSON_THROW_ON_ERROR));
        $outcome = $this->execution->execute(
            'support', 'support.ticket.transition', $ticket->value, $requestKey,
            $fingerprint, $actor->value,
            function (string $attempt) use (
                $ticket, $expectedRevision, $next, $actor, $reason, $customerWaitAction,
            ): ExecutionOutcome {
                SecurityChangeFence::acquire();
                $before = $this->ledger->snapshot($ticket);
                if (($before['revision'] ?? null) !== $expectedRevision) {
                    throw new InvalidArgumentException('Support ticket is unavailable or stale.');
                }
                if ($next === SupportTicketState::AwaitingCustomer
                    && ($customerWaitAction === null || $customerWaitAction === ''
                        || trim($customerWaitAction) !== $customerWaitAction
                        || mb_strlen($customerWaitAction) > 500
                        || preg_match('/[\r\n\x00]/', $customerWaitAction) === 1)) {
                    throw new InvalidArgumentException('A specific Support customer action is required.');
                }
                if ($next !== SupportTicketState::AwaitingCustomer && $customerWaitAction !== null) {
                    throw new InvalidArgumentException('Support customer wait action is unavailable for this transition.');
                }
                if (($before['state'] ?? null) === SupportTicketState::Submitted->value
                    && $next === SupportTicketState::InProgress) {
                    if (($before['triaged_at'] ?? null) === null) {
                        throw new InvalidArgumentException('Support ticket requires triage before entering progress.');
                    }
                }
                $requiresCurrentResponsibility = (
                    ($before['state'] ?? null) === SupportTicketState::Submitted->value
                    && $next === SupportTicketState::InProgress
                ) || in_array($next, [SupportTicketState::AwaitingCustomer, SupportTicketState::AwaitingExternal], true);
                if ($requiresCurrentResponsibility) {
                    $responsibility = $this->responsibilities->currentSnapshot($ticket);
                    if ($responsibility === null) {
                        throw new InvalidArgumentException('Support ticket requires current responsibility for this operation.');
                    }
                    $before['current_responsibility'] = $responsibility;
                }
                $this->authority->verify('support_tickets.transition', $actor, $before, [
                    ...$before, 'state' => $next->value, 'revision' => $expectedRevision + 1,
                    'customer_wait_action' => $customerWaitAction,
                ], $reason);

                $revision = $this->ledger->transition(
                    $ticket, $expectedRevision, $next, $actor, $reason, $customerWaitAction,
                );
                $event = match ($next) {
                    SupportTicketState::AwaitingCustomer =>
                        SupportNotificationExecutionContracts::TICKET_AWAITING_CUSTOMER,
                    SupportTicketState::Resolved => SupportNotificationExecutionContracts::TICKET_RESOLVED,
                    SupportTicketState::Closed => SupportNotificationExecutionContracts::TICKET_CLOSED,
                    SupportTicketState::Cancelled => SupportNotificationExecutionContracts::TICKET_CANCELLED,
                    SupportTicketState::Rejected => SupportNotificationExecutionContracts::TICKET_REJECTED,
                    SupportTicketState::InProgress => ($before['state'] ?? null) === SupportTicketState::Resolved->value
                        ? SupportNotificationExecutionContracts::TICKET_REOPENED : null,
                    default => null,
                };
                if ($event !== null) {
                    $payload = [
                        'ticket_reference' => $before['ticket_reference'],
                        'state' => $next->value,
                        'support_scope_reference' => $before['scope_reference'],
                    ];
                    if ($next === SupportTicketState::Closed || $next === SupportTicketState::Cancelled) {
                        $payload['close_revision'] = $revision;
                    } elseif ($next === SupportTicketState::Rejected) {
                        $payload['rejection_revision'] = $revision;
                    }
                    SupportNotificationExecutionContracts::record($this->execution, $attempt, $event, $payload);
                }

                return new ExecutionOutcome('transitioned:'.$ticket->value.':'.$revision.':'.$next->value, [
                    'state' => $next->value,
                    'revision' => $revision,
                ]);
            },
        );

        $pattern = '/^transitioned:'.preg_quote($ticket->value, '/').':([0-9]+):'
            .preg_quote($next->value, '/').'$/D';
        if (preg_match($pattern, $outcome, $matches) !== 1) {
            throw new InvalidArgumentException('Support ticket transition outcome is unavailable.');
        }

        return (int) $matches[1];
    }

    public function assessTriage(
        CanonicalIdentifier $ticket,
        int $expectedRevision,
        SupportTicketImpact $impact,
        SupportTicketUrgency $urgency,
        CanonicalIdentifier $actor,
        string $reason,
        ?SupportTicketPriority $validatedPriority = null,
    ): int {
        $matrixAssessment = SupportTicketTriageAssessment::fromReported($impact, $urgency);
        $assessment = new SupportTicketTriageAssessment($impact, $urgency,
            $validatedPriority ?? $matrixAssessment->priority);
        $fingerprint = hash('sha256', json_encode([
            'ticket' => $ticket->value, 'expected_revision' => $expectedRevision,
            'impact' => $impact->value, 'urgency' => $urgency->value,
            'priority' => $assessment->priority->value, 'actor' => $actor->value, 'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
        $requestKey = hash('sha256', json_encode([
            'support.ticket.triage', $ticket->value, $expectedRevision,
        ], JSON_THROW_ON_ERROR));
        $outcome = $this->execution->execute(
            'support', 'support.ticket.triage', $ticket->value, $requestKey, $fingerprint, $actor->value,
            function () use ($ticket, $expectedRevision, $assessment, $actor, $reason): ExecutionOutcome {
                SecurityChangeFence::acquire();
                $before = $this->ledger->snapshot($ticket);
                if (($before['revision'] ?? null) !== $expectedRevision) {
                    throw new InvalidArgumentException('Support ticket is unavailable or stale.');
                }
                if (($before['ticket_type'] ?? null) === 'security_incident'
                    && $this->priorityRank($assessment->priority) > $this->priorityRank(
                        SupportTicketPriority::tryFrom((string) ($before['priority'] ?? ''))
                            ?? throw new InvalidArgumentException('Support ticket priority is unavailable.'),
                    )) {
                    throw new InvalidArgumentException('Security incident priority cannot be reduced.');
                }
                $this->authority->verify('support_tickets.triage', $actor, $before, [
                    ...$before, 'impact' => $assessment->impact->value, 'urgency' => $assessment->urgency->value,
                    'priority' => $assessment->priority->value, 'revision' => $expectedRevision + 1,
                ], $reason);
                $revision = $this->ledger->assessTriage($ticket, $expectedRevision, $assessment, $actor, $reason);

                return new ExecutionOutcome('triaged:'.$ticket->value.':'.$revision, [
                    'impact' => $assessment->impact->value, 'urgency' => $assessment->urgency->value,
                    'priority' => $assessment->priority->value, 'revision' => $revision,
                ]);
            },
        );
        if (preg_match('/^triaged:'.preg_quote($ticket->value, '/').':([0-9]+)$/D', $outcome, $matches) !== 1) {
            throw new InvalidArgumentException('Support ticket triage outcome is unavailable.');
        }

        return (int) $matches[1];
    }

    private function priorityRank(SupportTicketPriority $priority): int
    {
        return match ($priority) {
            SupportTicketPriority::P1 => 1,
            SupportTicketPriority::P2 => 2,
            SupportTicketPriority::P3 => 3,
            SupportTicketPriority::P4 => 4,
        };
    }
}
