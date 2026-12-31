<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;

/** One version-bound state write belonging to a lifecycle operation. */
final readonly class BusinessLifecycleTransition
{
    public function __construct(
        public CanonicalIdentifier $businessId,
        public BusinessKind $kind,
        public BusinessState $from,
        public BusinessState $to,
        public int $expectedVersion,
        public CanonicalIdentifier $operationId,
        public ?CanonicalIdentifier $parentCausationOperationId = null,
    ) {}
}
