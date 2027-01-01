<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Immutable transition intent; it does not register a type or activate a module. */
final readonly class RecordTypeDefinitionTransitionPlan
{
    public function __construct(
        public CanonicalIdentifier $definitionId,
        public int $expectedVersion,
        public RecordTypeDefinitionState $from,
        public RecordTypeDefinitionState $to,
        public string $contextReference,
        public string $actorReference,
        public DateTimeImmutable $transitionedAt,
        public string $reasonReference,
        public CanonicalIdentifier $correlationId,
        public string $authorizationEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}
}
