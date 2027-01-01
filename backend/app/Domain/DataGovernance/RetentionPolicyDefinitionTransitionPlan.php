<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Immutable transition intent; the owning operation performs authorization and persistence. */
final readonly class RetentionPolicyDefinitionTransitionPlan
{
    public function __construct(
        public CanonicalIdentifier $definitionId,
        public int $expectedVersion,
        public RetentionPolicyDefinitionState $from,
        public RetentionPolicyDefinitionState $to,
        public string $contextReference,
        public string $actorReference,
        public DateTimeImmutable $transitionedAt,
        public string $reasonReference,
        public CanonicalIdentifier $correlationId,
        public string $authorizationEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}
}
