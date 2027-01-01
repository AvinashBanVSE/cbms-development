<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Independently resolved review facts; unknown facts require escalation. */
final readonly class PreservationHoldReviewEvidence
{
    public function __construct(
        public ?bool $holdRemainsActive,
        public ?bool $reviewerAuthorityVerified,
        public ?bool $lawfulPurposeRemainsApplicable,
        public ?bool $affectedScopeAndCopiesReviewed,
        public ?bool $reviewIsDue,
        public ?bool $mandatoryAuditAvailable,
    ) {}

    public function isComplete(): bool
    {
        return $this->holdRemainsActive === true
            && $this->reviewerAuthorityVerified === true
            && $this->lawfulPurposeRemainsApplicable === true
            && $this->affectedScopeAndCopiesReviewed === true
            && $this->reviewIsDue === true
            && $this->mandatoryAuditAvailable === true;
    }
}
