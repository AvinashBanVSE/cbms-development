<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact current lifecycle identity used for optimistic operation planning. */
final readonly class BusinessLifecycleEntityVersion
{
    public function __construct(
        public CanonicalIdentifier $id,
        public BusinessKind $kind,
        public BusinessState $state,
        public int $version,
        public ?CanonicalIdentifier $parentOrganizationId = null,
        public ?CanonicalIdentifier $lastLifecycleOperationId = null,
        public ?CanonicalIdentifier $parentCausationOperationId = null,
    ) {
        if ($version < 1 || ($kind->isUnit() !== ($parentOrganizationId !== null))) {
            throw new InvalidArgumentException('Business lifecycle context is incomplete.');
        }
    }
}
