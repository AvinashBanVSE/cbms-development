<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Domain\BusinessRelationships\BusinessMappingState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Exact prior and applied mapping state within a Parent-Caused Lifecycle Operation. */
final readonly class BusinessLifecycleMappingSnapshotEntry
{
    public function __construct(
        public CanonicalIdentifier $mappingId,
        public CanonicalIdentifier $distributorId,
        public CanonicalIdentifier $shopId,
        public BusinessMappingState $priorState,
        public int $priorVersion,
        public DateTimeImmutable $expiresAt,
        public BusinessMappingState $appliedState,
        public ?int $appliedVersion,
        public ?CanonicalIdentifier $appliedOperationId,
        public bool $changedByOperation,
    ) {}
}
