<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Immutable causation record for one Parent-Caused Lifecycle Operation. */
final readonly class BusinessLifecycleOperationSnapshot
{
    /**
     * @param  list<BusinessLifecycleSnapshotEntry>  $children
     * @param  list<BusinessLifecycleMappingSnapshotEntry>  $mappings
     */
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $parentOrganizationId,
        public BusinessState $parentPriorState,
        public int $parentPriorVersion,
        public BusinessState $parentAppliedState,
        public int $parentAppliedVersion,
        public string $actorReference,
        public string $reason,
        public ?string $approvalReference,
        public DateTimeImmutable $effectiveAt,
        public array $children,
        public array $mappings = [],
    ) {}
}
