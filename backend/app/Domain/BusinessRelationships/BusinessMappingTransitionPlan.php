<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** One approved mapping state change bound to its current version and cause. */
final readonly class BusinessMappingTransitionPlan
{
    public function __construct(
        public CanonicalIdentifier $mappingId,
        public BusinessMappingState $from,
        public BusinessMappingState $to,
        public int $expectedVersion,
        public CanonicalIdentifier $operationId,
        public string $actorReference,
        public string $reason,
        public DateTimeImmutable $effectiveAt,
        public ?CanonicalIdentifier $parentCausationOperationId = null,
    ) {}
}
