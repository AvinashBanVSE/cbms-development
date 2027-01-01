<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Current validation evidence for one definition transition. */
final readonly class RetentionPolicyDefinitionEvidence
{
    public function __construct(
        public CanonicalIdentifier $definitionId,
        public int $expectedVersion,
        public RetentionPolicyDefinitionState $from,
        public RetentionPolicyDefinitionState $to,
        public ?bool $existingProtectionMaintained,
        public ?bool $effectivePublishedVersionEligible = null,
        public ?bool $activationValidated = null,
        public ?bool $impactReviewed = null,
        public ?bool $dependentTypesGoverned = null,
        public ?bool $retirementAuthorized = null,
    ) {}

    public function appliesTo(
        CanonicalIdentifier $definitionId,
        int $expectedVersion,
        RetentionPolicyDefinitionState $from,
        RetentionPolicyDefinitionState $to,
    ): bool {
        return $this->definitionId->value === $definitionId->value
            && $this->expectedVersion === $expectedVersion
            && $this->from === $from
            && $this->to === $to;
    }
}
