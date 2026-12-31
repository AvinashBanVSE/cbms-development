<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Domain\BusinessRelationships\BusinessMappingTransitionPlan;

/** Complete parent and direct-child state plan plus the pre-operation snapshot. */
final readonly class BusinessLifecycleCascadePlan
{
    /**
     * @param  list<BusinessLifecycleTransition>  $transitions
     * @param  list<BusinessMappingTransitionPlan>  $mappingTransitions
     */
    public function __construct(
        public BusinessLifecycleOperationSnapshot $snapshot,
        public array $transitions,
        public array $mappingTransitions = [],
    ) {}
}
