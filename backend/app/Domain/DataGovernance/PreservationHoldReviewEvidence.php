<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Independently resolved review facts; unknown facts require escalation. */
final readonly class PreservationHoldReviewEvidence
{
    public function __construct(
        public CanonicalIdentifier $reviewId,
        public CanonicalIdentifier $holdId,
        public int $expectedHoldVersion,
        public DateTimeImmutable $reviewedAt,
        public ?bool $holdRemainsActive,
        public ?bool $reviewerAuthorityVerified,
        public ?bool $lawfulPurposeRemainsApplicable,
        public ?bool $affectedScopeAndCopiesReviewed,
        public ?bool $reviewIsDue,
        public ?bool $mandatoryAuditAvailable,
        public ?string $mandatoryAuditEvidenceReference = null,
    ) {}

    public function appliesTo(
        CanonicalIdentifier $reviewId,
        CanonicalIdentifier $holdId,
        int $expectedHoldVersion,
        DateTimeImmutable $reviewedAt,
    ): bool {
        return $this->reviewId->value === $reviewId->value
            && $this->holdId->value === $holdId->value
            && $this->expectedHoldVersion === $expectedHoldVersion
            && $this->reviewedAt == $reviewedAt;
    }

    public function isComplete(): bool
    {
        return $this->holdRemainsActive === true
            && $this->reviewerAuthorityVerified === true
            && $this->lawfulPurposeRemainsApplicable === true
            && $this->affectedScopeAndCopiesReviewed === true
            && $this->reviewIsDue === true
            && $this->mandatoryAuditAvailable === true
            && $this->safeMandatoryAuditEvidenceReference() !== null;
    }

    public function safeMandatoryAuditEvidenceReference(): ?string
    {
        return $this->mandatoryAuditEvidenceReference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->mandatoryAuditEvidenceReference) === 1
                ? $this->mandatoryAuditEvidenceReference
                : null;
    }
}
