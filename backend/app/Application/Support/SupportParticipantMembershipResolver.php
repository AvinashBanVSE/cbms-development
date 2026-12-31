<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;

/** Resolves current participant membership and scope from the authoritative identity/business source. */
interface SupportParticipantMembershipResolver
{
    public function resolve(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
        string $scopeReference, string $purpose): SupportParticipantMembershipEvidence;
}
