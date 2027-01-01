<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use DateTimeImmutable;

/** Exact Parent and individually Closed direct children required before Organization closure. */
final readonly class BusinessLifecycleOrganizationClosurePlan
{
    /** @param list<BusinessLifecycleEntityVersion> $children */
    public function __construct(
        public BusinessLifecycleTransition $transition,
        public array $children,
        public BusinessClosureReadinessEvidence $readinessEvidence,
        public string $actorReference,
        public string $reason,
        public ?string $approvalReference,
        public DateTimeImmutable $effectiveAt,
    ) {}
}
