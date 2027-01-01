<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Domain\BusinessRelationships\BusinessMappingTransitionPlan;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Exact single-unit closure and its independent mapping deactivation effects. */
final readonly class BusinessLifecycleClosurePlan
{
    /** @param list<BusinessMappingTransitionPlan> $mappingTransitions */
    public function __construct(
        public BusinessLifecycleTransition $transition,
        public CanonicalIdentifier $parentOrganizationId,
        public array $mappingTransitions,
        public BusinessClosureReadinessEvidence $readinessEvidence,
        public string $actorReference,
        public string $reason,
        public ?string $approvalReference,
        public DateTimeImmutable $effectiveAt,
    ) {}
}
