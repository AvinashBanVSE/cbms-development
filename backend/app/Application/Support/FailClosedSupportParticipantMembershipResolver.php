<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Production default until an authoritative membership source is wired and qualified. */
final class FailClosedSupportParticipantMembershipResolver implements SupportParticipantMembershipResolver
{
    public function resolve(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
        string $scopeReference, string $purpose): SupportParticipantMembershipEvidence
    {
        throw new InvalidArgumentException('Support participant membership authority is unavailable.');
    }
}
