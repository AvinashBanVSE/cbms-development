<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Current release checks; null represents evidence that has not been resolved. */
final readonly class PreservationHoldReleaseEvidence
{
    public function __construct(
        public CanonicalIdentifier $holdId,
        public int $expectedVersion,
        public ?bool $releaseAuthorityVerified,
        public bool $approvalRequired,
        public ?bool $approvalSatisfied,
        public ?bool $impactedRecordsReviewed,
        public ?bool $overlappingHoldsReviewed,
        public ?string $reason,
        public ?string $approvalReference = null,
    ) {}

    public function appliesTo(CanonicalIdentifier $holdId, int $expectedVersion): bool
    {
        return $this->holdId->value === $holdId->value && $this->expectedVersion === $expectedVersion;
    }
}
