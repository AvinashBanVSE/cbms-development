<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** One exact Sub-Portal transition; Customer Organizations are not part of this operation. */
final readonly class BusinessLifecycleProviderTransitionPlan
{
    public function __construct(
        public BusinessLifecycleTransition $transition,
        public ?CanonicalIdentifier $expectedLifecycleOperationId,
        public string $actorReference,
        public string $reason,
        public ?string $approvalReference,
        public DateTimeImmutable $effectiveAt,
    ) {}
}
