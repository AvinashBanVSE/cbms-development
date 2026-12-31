<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

/** Complete parent and direct-child state plan plus the pre-operation snapshot. */
final readonly class BusinessLifecycleCascadePlan
{
    /** @param list<BusinessLifecycleTransition> $transitions */
    public function __construct(
        public BusinessLifecycleOperationSnapshot $snapshot,
        public array $transitions,
    ) {}
}
