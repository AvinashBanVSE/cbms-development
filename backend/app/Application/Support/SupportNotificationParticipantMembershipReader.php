<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Communication\SupportParticipantNotificationMembershipEvidence;
use App\Application\Communication\SupportParticipantNotificationMembershipReader;
use App\Shared\Identity\CanonicalIdentifier;

/** Adapts the Support-owned current membership authority to the notification selector contract. */
final readonly class SupportNotificationParticipantMembershipReader implements SupportParticipantNotificationMembershipReader
{
    public function __construct(private SupportParticipantMembershipResolver $membership) {}

    public function currentMembership(
        CanonicalIdentifier $ticket,
        string $participantReference,
        string $participantRole,
        string $scopeReference,
        string $purpose,
    ): ?SupportParticipantNotificationMembershipEvidence {
        $evidence = $this->membership->resolve($ticket, $participantReference, $participantRole, $scopeReference, $purpose);
        if (! $evidence->matches($ticket, $participantReference, $participantRole, $scopeReference, $purpose)) {
            return null;
        }

        return new SupportParticipantNotificationMembershipEvidence(
            $evidence->ticket, $evidence->participantReference, $evidence->participantRole,
            $evidence->scopeReference, $evidence->purpose, $evidence->membershipEvidenceReference,
        );
    }
}
