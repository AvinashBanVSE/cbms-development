<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

/** Owning Support adapter for current participant membership used by notification selectors. */
interface SupportParticipantNotificationMembershipReader
{
    public function currentMembership(
        CanonicalIdentifier $ticket,
        string $participantReference,
        string $participantRole,
        string $scopeReference,
        string $purpose,
    ): ?SupportParticipantNotificationMembershipEvidence;
}
