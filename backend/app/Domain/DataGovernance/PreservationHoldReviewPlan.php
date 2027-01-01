<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Append-only review result; neither outcome releases or narrows protection. */
final readonly class PreservationHoldReviewPlan
{
    public function __construct(
        public CanonicalIdentifier $reviewId,
        public CanonicalIdentifier $holdId,
        public int $expectedHoldVersion,
        public DateTimeImmutable $reviewedAt,
        public PreservationHoldReviewOutcome $outcome,
        public ?string $mandatoryAuditEvidenceReference = null,
    ) {}
}
