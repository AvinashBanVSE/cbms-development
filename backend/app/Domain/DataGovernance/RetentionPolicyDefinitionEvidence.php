<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Current validation evidence for one definition transition. */
final readonly class RetentionPolicyDefinitionEvidence
{
    public function __construct(
        public ?bool $existingProtectionMaintained,
        public ?bool $effectivePublishedVersionEligible = null,
        public ?bool $activationValidated = null,
        public ?bool $impactReviewed = null,
        public ?bool $dependentTypesGoverned = null,
        public ?bool $retirementAuthorized = null,
    ) {}
}
