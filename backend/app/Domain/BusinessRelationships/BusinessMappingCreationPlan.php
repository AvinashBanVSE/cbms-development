<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** New independent Pending request with its original absolute expiry and operation evidence. */
final readonly class BusinessMappingCreationPlan
{
    public function __construct(
        public BusinessMappingRecord $mapping,
        public CanonicalIdentifier $operationId,
        public string $actorReference,
        public string $reason,
        public DateTimeImmutable $effectiveAt,
    ) {}
}
