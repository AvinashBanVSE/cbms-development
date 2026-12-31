<?php

declare(strict_types=1);

namespace App\Domain\Hostname;

use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact entity types allowed to own custom hostname mappings. */
final readonly class HostnameMappingOwner
{
    public function __construct(
        public CanonicalIdentifier $id,
        public BusinessKind $kind,
    ) {
        if (! in_array($kind, [BusinessKind::Provider, BusinessKind::Organization], true)) {
            throw new InvalidArgumentException('Only an eligible Sub-Portal or Organization may own a custom hostname.');
        }
    }

    public function isSameEntity(self $other): bool
    {
        return $this->id->value === $other->id->value && $this->kind === $other->kind;
    }
}
