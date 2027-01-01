<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Version-bound transition proposal; persistence and authorization remain owning contracts. */
final readonly class ControlledGovernanceWorkTransitionPlan
{
    public function __construct(
        public CanonicalIdentifier $workId,
        public int $expectedVersion,
        public ControlledGovernanceWorkState $from,
        public ControlledGovernanceWorkState $to,
        public string $contextReference,
        public string $actorReference,
        public DateTimeImmutable $transitionedAt,
        public string $reasonReference,
        public CanonicalIdentifier $correlationId,
        public string $authorizationEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}
}
