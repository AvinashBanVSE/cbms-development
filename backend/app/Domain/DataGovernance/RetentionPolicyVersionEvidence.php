<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Verified publication/discard prerequisites; no field activates a version. */
final readonly class RetentionPolicyVersionEvidence
{
    public function __construct(
        public CanonicalIdentifier $versionId,
        public RetentionPolicyVersionState $from,
        public RetentionPolicyVersionState $to,
        public ?bool $authorized,
        public ?bool $semanticValidationComplete = null,
        public ?bool $impactReviewed = null,
        public ?bool $parentEligible = null,
    ) {}

    public function appliesTo(
        CanonicalIdentifier $versionId,
        RetentionPolicyVersionState $from,
        RetentionPolicyVersionState $to,
    ): bool {
        return $this->versionId->value === $versionId->value
            && $this->from === $from
            && $this->to === $to;
    }
}
