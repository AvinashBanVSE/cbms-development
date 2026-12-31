<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

/** Safe restoration writes and exact-snapshot entries withheld by later changes. */
final readonly class BusinessLifecycleRestorationPlan
{
    /**
     * @param  list<BusinessLifecycleTransition>  $transitions
     * @param  list<BusinessLifecycleSnapshotEntry>  $preservedEntries
     */
    public function __construct(
        public BusinessLifecycleOperationSnapshot $snapshot,
        public array $transitions,
        public array $preservedEntries,
    ) {}
}
