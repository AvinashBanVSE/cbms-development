<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies central authority before granting, revoking or revalidating diagnostic access. */
final readonly class AuthorizedSupportDiagnosticDisclosureOperations
{
    public function __construct(
        private SupportDiagnosticDisclosureLedger $ledger,
        private SupportTicketLedger $tickets,
        private AuthorityChangeGuard $authority,
    ) {}

    public function grant(
        CanonicalIdentifier $disclosure,
        CanonicalIdentifier $ticket,
        string $requesterReference,
        string $recipientReference,
        string $purpose,
        string $fieldScope,
        string $projectionReference,
        string $underlyingAuthorityReference,
        string $approvalReference,
        DateTimeInterface $expiresAt,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use (
            $disclosure, $ticket, $requesterReference, $recipientReference, $purpose, $fieldScope,
            $projectionReference, $underlyingAuthorityReference, $approvalReference, $expiresAt,
            $idempotencyKey, $actor, $reason,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $before = $this->tickets->snapshot($ticket);
            $this->authority->verify('support_diagnostic_disclosures.grant', $actor, $before, [
                ...$before, 'record_family' => 'support', 'record_type' => 'support_diagnostic_disclosure',
                'record_id' => $disclosure->value, 'ticket_id' => $ticket->value,
                'recipient_reference' => $recipientReference, 'purpose' => $purpose,
                'field_scope' => $fieldScope, 'projection_reference' => $projectionReference,
                'underlying_authority_reference' => $underlyingAuthorityReference,
                'approval_reference' => $approvalReference, 'expires_at' => $expiresAt->format(DATE_ATOM),
                'revision' => 1,
            ], $reason);

            return $this->ledger->grant(
                $disclosure, $ticket, $requesterReference, $recipientReference, $purpose, $fieldScope,
                $projectionReference, $underlyingAuthorityReference, $approvalReference, $expiresAt,
                $idempotencyKey, $actor, $reason,
            );
        }, 3);
    }

    public function revoke(
        CanonicalIdentifier $disclosure,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($disclosure, $expectedRevision, $actor, $reason): int {
            SecurityChangeFence::acquire();
            $before = $this->ledger->snapshot($disclosure);
            if (($before['revision'] ?? null) !== $expectedRevision) {
                throw new InvalidArgumentException('Support diagnostic disclosure is unavailable or stale.');
            }
            $this->authority->verify('support_diagnostic_disclosures.revoke', $actor, $before, [
                ...$before, 'revoked_at' => now()->toISOString(), 'revision' => $expectedRevision + 1,
            ], $reason);

            return $this->ledger->revoke($disclosure, $expectedRevision, $actor, $reason);
        }, 3);
    }

    /** @return array<string,string|int|null> */
    public function assertUsable(
        CanonicalIdentifier $disclosure,
        CanonicalIdentifier $ticket,
        string $recipientReference,
        string $purpose,
        string $projectionReference,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        return DB::transaction(function () use (
            $disclosure, $ticket, $recipientReference, $purpose, $projectionReference, $actor, $reason,
        ): array {
            SecurityChangeFence::acquire();
            $before = $this->ledger->snapshot($disclosure);
            $this->authority->verify('support_diagnostic_disclosures.read', $actor, $before, [
                ...$before, 'ticket_id' => $ticket->value, 'recipient_reference' => $recipientReference,
                'purpose' => $purpose, 'projection_reference' => $projectionReference,
            ], $reason);

            return $this->ledger->assertUsable(
                $disclosure, $ticket, $recipientReference, $purpose, $projectionReference,
            );
        }, 3);
    }
}
