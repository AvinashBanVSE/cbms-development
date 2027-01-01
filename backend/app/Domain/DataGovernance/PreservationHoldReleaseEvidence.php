<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Current release checks; null represents evidence that has not been resolved. */
final readonly class PreservationHoldReleaseEvidence
{
    public function __construct(
        public ?bool $releaseAuthorityVerified,
        public bool $approvalRequired,
        public ?bool $approvalSatisfied,
        public ?bool $impactedRecordsReviewed,
        public ?bool $overlappingHoldsReviewed,
        public ?string $reason,
    ) {}
}
