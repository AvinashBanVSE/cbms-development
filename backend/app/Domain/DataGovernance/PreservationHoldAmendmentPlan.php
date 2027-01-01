<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Append-only, linked scope change proposal; it does not rewrite the hold. */
final readonly class PreservationHoldAmendmentPlan
{
    public function __construct(
        public CanonicalIdentifier $amendmentId,
        public CanonicalIdentifier $holdId,
        public int $expectedHoldVersion,
        public PreservationHoldScope $previousScope,
        public PreservationHoldScope $newScope,
        public PreservationHoldScopeChange $change,
        public string $reasonReference,
        public DateTimeImmutable $effectiveAt,
        public ?string $applicableApprovalReference = null,
    ) {}
}
