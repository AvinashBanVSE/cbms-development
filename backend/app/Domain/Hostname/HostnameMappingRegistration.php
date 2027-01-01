<?php

declare(strict_types=1);

namespace App\Domain\Hostname;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact persistent registry identity and currently assigned owner slot. */
final readonly class HostnameMappingRegistration
{
    public function __construct(
        public CanonicalIdentifier $id,
        public HostnameMappingOwner $owner,
        public NormalizedHostname $hostname,
        public HostnameMappingSlot $slot,
        public HostnameMappingState $state,
        public int $generation,
        public bool $wasEverActive,
        public ?CanonicalIdentifier $replacesMappingId = null,
    ) {
        if ($generation < 1 || ($state === HostnameMappingState::Active && ! $wasEverActive) ||
            ($slot === HostnameMappingSlot::ReplacementCandidate &&
                ($state === HostnameMappingState::Active || $replacesMappingId === null ||
                    $replacesMappingId->value === $id->value)) ||
            ($slot === HostnameMappingSlot::Primary && $replacesMappingId !== null)) {
            throw new InvalidArgumentException('Hostname mapping slot or generation is invalid.');
        }
    }
}
