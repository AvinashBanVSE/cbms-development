<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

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
    ) {
        if ($expectedVersion < 1 || $expectedVersion === PHP_INT_MAX) {
            throw new InvalidArgumentException('Business lifecycle transition version cannot advance.');
        }
    }
}
