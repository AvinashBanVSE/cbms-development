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
        public ?string $mandatoryAuditEvidenceReference = null,
    ) {}

    public function appliesTo(CanonicalIdentifier $holdId, int $expectedVersion): bool
    {
        return $this->holdId->value === $holdId->value && $this->expectedVersion === $expectedVersion;
    }

    public function safeMandatoryAuditEvidenceReference(): ?string
    {
        return $this->mandatoryAuditEvidenceReference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->mandatoryAuditEvidenceReference) === 1
                ? $this->mandatoryAuditEvidenceReference
                : null;
    }
}
