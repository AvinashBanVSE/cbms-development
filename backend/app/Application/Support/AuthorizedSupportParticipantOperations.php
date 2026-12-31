<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies central authority before participant grants, revocations or reads. */
final readonly class AuthorizedSupportParticipantOperations
{
    private SupportParticipantMembershipResolver $membership;

    public function __construct(
        private SupportParticipantLedger $ledger,
        private SupportTicketLedger $tickets,
        private AuthorityChangeGuard $authority,
        ?SupportParticipantMembershipResolver $membership = null,
    ) {
        $this->membership = $membership ?? new DatabaseSupportParticipantMembershipResolver;
    }

    public function add(
        CanonicalIdentifier $participant,
        CanonicalIdentifier $ticket,
        string $participantReference,
        string $participantRole,
        string $scopeReference,
        string $purpose,
        string $classification,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use (
            $participant, $ticket, $participantReference, $participantRole, $scopeReference, $purpose,
            $classification, $idempotencyKey, $actor, $reason,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $membership = $this->membership->resolve(
                $ticket, $participantReference, $participantRole, $scopeReference, $purpose,
            );
            if (! $membership->matches($ticket, $participantReference, $participantRole, $scopeReference, $purpose)) {
                throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
            }
            $before = $this->tickets->snapshot($ticket);
            $this->authority->verify('support_participants.add', $actor, $before, [
                ...$before, 'record_family' => 'support', 'record_type' => 'support_ticket_participant',
                'record_id' => $participant->value, 'ticket_id' => $ticket->value,
                'participant_reference' => $participantReference, 'participant_role' => $participantRole,
                'scope_reference' => $scopeReference, 'purpose' => $purpose, 'classification' => $classification,
                'membership_evidence_reference' => $membership->membershipEvidenceReference,
            ], $reason);

            return $this->ledger->add(
                $participant, $ticket, $participantReference, $participantRole, $scopeReference,
                $purpose, $membership->membershipEvidenceReference, $classification, $idempotencyKey, $actor, $reason,
            );
        }, 3);
    }

    public function revoke(CanonicalIdentifier $participant, int $expectedRevision,
        CanonicalIdentifier $actor, string $reason): int
    {
        return DB::transaction(function () use ($participant, $expectedRevision, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $before = $this->ledger->snapshot($participant);
            if (($before['revision'] ?? null) !== $expectedRevision) {
                throw new InvalidArgumentException('Support participant is unavailable or stale.');
            }
            $this->authority->verify('support_participants.revoke', $actor, $before, [
                ...$before, 'revoked_at' => now()->toISOString(), 'revision' => $expectedRevision + 1,
            ], $reason);

            return $this->ledger->revoke($participant, $expectedRevision, $actor, $reason);
        }, 3);
    }

    /** @return array<string,string|int|null> */
    public function assertCurrent(CanonicalIdentifier $participant, CanonicalIdentifier $ticket,
        string $participantReference, string $purpose, CanonicalIdentifier $actor, string $reason): array
    {
        return DB::transaction(function () use ($participant, $ticket, $participantReference, $purpose, $actor, $reason): array {
            SecurityChangeFence::acquire();
            $before = $this->ledger->snapshot($participant);
            if (($before['ticket_id'] ?? null) !== $ticket->value
                || ($before['participant_reference'] ?? null) !== $participantReference
                || ($before['purpose'] ?? null) !== $purpose) {
                throw new InvalidArgumentException('Support participant is unavailable or revoked.');
            }
            if (! is_string($before['membership_evidence_reference'] ?? null)
                || trim($before['membership_evidence_reference']) === '') {
                throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
            }
            $membership = $this->membership->resolve(
                $ticket,
                (string) $before['participant_reference'],
                (string) ($before['participant_role'] ?? ''),
                (string) ($before['scope_reference'] ?? ''),
                (string) $before['purpose'],
            );
            if (! $membership->matches(
                $ticket,
                (string) $before['participant_reference'],
                (string) ($before['participant_role'] ?? ''),
                (string) ($before['scope_reference'] ?? ''),
                (string) $before['purpose'],
            )) {
                throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
            }
            $this->authority->verify('support_participants.read', $actor, $before, [
                ...$before, 'ticket_id' => $ticket->value, 'participant_reference' => $participantReference,
                'purpose' => $purpose,
                'current_membership_evidence_reference' => $membership->membershipEvidenceReference,
            ], $reason);

            return $this->ledger->assertCurrent($participant, $ticket, $participantReference, $purpose);
        }, 3);
    }
}
