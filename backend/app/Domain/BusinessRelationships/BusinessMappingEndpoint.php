<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Current authoritative endpoint state and independent mapping eligibility. */
final readonly class BusinessMappingEndpoint
{
    public function __construct(
        public CanonicalIdentifier $id,
        public BusinessKind $kind,
        public BusinessState $state,
        public bool $mappingEligible,
        public int $version,
    ) {
        if (! $kind->isUnit() || $version < 1) {
            throw new InvalidArgumentException('Mapping endpoint context is invalid.');
        }
    }
}
