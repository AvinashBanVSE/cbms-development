<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/**
 * Immutable causation record for one Parent-Caused Lifecycle Operation.
 *
 * @property-read list<BusinessLifecycleSnapshotEntry> $children
 * @property-read list<BusinessLifecycleMappingSnapshotEntry> $mappings
 */
final readonly class BusinessLifecycleOperationSnapshot
{
    public CanonicalIdentifier $snapshotId;

    /** @var list<BusinessLifecycleSnapshotEntry> */
    public array $children;

    /** @var list<BusinessLifecycleMappingSnapshotEntry> */
    public array $mappings;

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
        array $children,
        array $mappings = [],
        ?CanonicalIdentifier $snapshotId = null,
    ) {
        $this->children = $children;
        $this->mappings = $mappings;
        $this->snapshotId = $snapshotId ?? CanonicalIdentifier::generate();
    }
}
