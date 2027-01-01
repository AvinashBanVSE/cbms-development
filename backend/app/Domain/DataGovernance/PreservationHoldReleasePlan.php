<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** A prepared transition only; persistence and audit belong to the owning operation. */
final readonly class PreservationHoldReleasePlan
{
    public function __construct(
        public CanonicalIdentifier $holdId,
        public int $expectedVersion,
        public PreservationHoldState $from,
        public PreservationHoldState $to,
        public string $reason,
        public ?string $approvalReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}
}
