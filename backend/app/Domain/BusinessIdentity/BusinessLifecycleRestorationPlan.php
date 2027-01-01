<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Domain\BusinessRelationships\BusinessMappingTransitionPlan;

/** Safe restoration writes and exact-snapshot entries withheld by later changes. */
final readonly class BusinessLifecycleRestorationPlan
{
    /**
     * @param  list<BusinessLifecycleTransition>  $transitions
     * @param  list<BusinessLifecycleSnapshotEntry>  $preservedEntries
     * @param  list<BusinessMappingTransitionPlan>  $mappingTransitions
     * @param  list<BusinessLifecycleMappingSnapshotEntry>  $preservedMappings
     */
    public function __construct(
        public BusinessLifecycleOperationSnapshot $snapshot,
        public BusinessLifecycleTransition $parentTransition,
        public array $transitions,
        public array $preservedEntries,
        public array $mappingTransitions,
        public array $preservedMappings,
        public string $actorReference,
        public string $reason,
        public ?string $approvalReference,
        public \DateTimeImmutable $effectiveAt,
    ) {}
}
