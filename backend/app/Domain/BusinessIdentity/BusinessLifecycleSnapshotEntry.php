<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;

/** Immutable pre-state and applied-state evidence for one direct child. */
final readonly class BusinessLifecycleSnapshotEntry
{
    public function __construct(
        public CanonicalIdentifier $businessId,
        public BusinessKind $kind,
        public CanonicalIdentifier $parentOrganizationId,
        public BusinessState $priorState,
        public int $priorVersion,
        public BusinessState $appliedState,
        public ?int $appliedVersion,
        public ?CanonicalIdentifier $appliedOperationId,
        public bool $changedByOperation,
    ) {}
}
