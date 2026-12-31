<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies central authority and exact source-ticket binding before IAR mutation. */
final readonly class AuthorizedInternalAssistanceOperations
{
    public function __construct(
        private InternalAssistanceRequestLedger $ledger,
        private AuthorityChangeGuard $authority,
        private SupportTicketLedger $tickets,
        private ExecutionTransaction $execution,
    ) {}

    public function create(
        CanonicalIdentifier $request,
        string $requestReference,
        CanonicalIdentifier $sourceTicket,
        string $submittingDeskReference,
        string $receivingDeskReference,
        string $purpose,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        DB::transaction(function () use (
            $request, $requestReference, $sourceTicket, $submittingDeskReference,
            $receivingDeskReference, $purpose, $idempotencyKey, $actor, $reason,
        ): void {
            $ticketSnapshot = $this->tickets->snapshot($sourceTicket);
            $this->authority->verify('support_iar.create', $actor, $ticketSnapshot, [
                'record_family' => 'support', 'record_type' => 'internal_assistance_request',
                'record_id' => $request->value, 'request_reference' => $requestReference,
                'source_ticket_id' => $sourceTicket->value,
                'submitting_desk_reference' => $submittingDeskReference,
                'receiving_desk_reference' => $receivingDeskReference, 'purpose' => $purpose,
                'state' => InternalAssistanceRequestState::Submitted->value, 'revision' => 1,
            ], $reason);
            $this->ledger->materializeSubmitted(
                $request, $requestReference, $sourceTicket, $submittingDeskReference,
                $receivingDeskReference, $purpose, $idempotencyKey, $actor, $reason,
            );
        });
    }

    public function transition(
        CanonicalIdentifier $request,
        int $expectedRevision,
        InternalAssistanceRequestState $next,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $idempotencyKey = 'support-iar-transition:'.$request->value.':'.$expectedRevision;
        $fingerprint = hash('sha256', json_encode([
            'request' => $request->value,
            'revision' => $expectedRevision,
            'next' => $next->value,
            'actor' => $actor->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));

        $outcome = $this->execution->execute(
            'support', 'support.iar.transition', $request->value, $idempotencyKey,
            $fingerprint, $actor->value,
            function (string $attempt) use ($request, $expectedRevision, $next, $actor, $reason): ExecutionOutcome {
                $before = $this->ledger->snapshot($request);
                if (($before['revision'] ?? null) !== $expectedRevision) {
                    throw new InvalidArgumentException('Internal Assistance Request is unavailable or stale.');
                }
                $ticketSnapshot = $this->tickets->snapshot(CanonicalIdentifier::fromString($before['source_ticket_id']));
                $boundBefore = [...$before, 'source_ticket_context' => $ticketSnapshot];
                $this->authority->verify('support_iar.transition', $actor, $boundBefore, [
                    ...$boundBefore, 'state' => $next->value, 'revision' => $expectedRevision + 1,
                ], $reason);

                $revision = $this->ledger->transition($request, $expectedRevision, $next, $actor, $reason);
                if (in_array($next, [InternalAssistanceRequestState::Accepted, InternalAssistanceRequestState::Rejected], true)) {
                    SupportNotificationExecutionContracts::record($this->execution,
                        $attempt,
                        SupportNotificationExecutionContracts::TICKET_REQUEST_DECISION, [
                            'ticket_reference' => $ticketSnapshot['ticket_reference'],
                            'request_reference' => $before['request_reference'],
                            'decision' => $next->value,
                            'support_scope_reference' => $ticketSnapshot['scope_reference'],
                        ],
                    );
                }

                return new ExecutionOutcome('revision:'.$revision, ['outcome' => 'transitioned', 'revision' => $revision]);
            },
        );

        if (preg_match('/^revision:([1-9][0-9]*)$/D', $outcome, $matches) !== 1) {
            throw new InvalidArgumentException('Internal Assistance Request outcome is unavailable.');
        }

        return (int) $matches[1];
    }
}
