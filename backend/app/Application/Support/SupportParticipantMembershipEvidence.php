<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Resolver-produced proof of exact current membership and scope for one participant grant. */
final readonly class SupportParticipantMembershipEvidence
{
    public function __construct(
        public CanonicalIdentifier $ticket,
        public string $participantReference,
        public string $participantRole,
        public string $scopeReference,
        public string $purpose,
        public string $membershipEvidenceReference,
    ) {
        foreach ([$participantReference, $participantRole, $scopeReference, $purpose, $membershipEvidenceReference] as $value) {
            if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
                || preg_match('/[\r\n\x00]/', $value) === 1) {
                throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
            }
        }
    }

    public function matches(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
        string $scopeReference, string $purpose): bool
    {
        return $this->ticket->value === $ticket->value
            && $this->participantReference === $participantReference
            && $this->participantRole === $participantRole
            && $this->scopeReference === $scopeReference
            && $this->purpose === $purpose;
    }
}
