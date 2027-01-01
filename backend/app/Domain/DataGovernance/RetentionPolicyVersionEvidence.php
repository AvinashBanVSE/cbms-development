<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Verified publication/discard prerequisites; no field activates a version. */
final readonly class RetentionPolicyVersionEvidence
{
    public function __construct(
        public ?bool $authorized,
        public ?bool $semanticValidationComplete = null,
        public ?bool $impactReviewed = null,
        public ?bool $parentEligible = null,
    ) {}
}
