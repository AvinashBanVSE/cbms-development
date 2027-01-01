<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Domain\BusinessRelationships\BusinessMappingTransitionPlan;

/**
 * Complete parent and direct-child state plan plus the pre-operation snapshot.
 *
 * @property-read list<BusinessLifecycleTransition> $transitions
 * @property-read list<BusinessMappingTransitionPlan> $mappingTransitions
 */
final readonly class BusinessLifecycleCascadePlan
{
    /** @var list<BusinessLifecycleTransition> */
    public array $transitions;

    /** @var list<BusinessMappingTransitionPlan> */
    public array $mappingTransitions;

    /**
     * @param  list<BusinessLifecycleTransition>  $transitions
     * @param  list<BusinessMappingTransitionPlan>  $mappingTransitions
     */
    public function __construct(
        public BusinessLifecycleOperationSnapshot $snapshot,
        array $transitions,
        array $mappingTransitions = [],
    ) {
        $this->transitions = $transitions;
        $this->mappingTransitions = $mappingTransitions;
    }
}
