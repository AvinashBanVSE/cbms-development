<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Direction-independent identity for the exact Distributor–Shop pair. */
final readonly class BusinessMappingPair
{
    private function __construct(
        public CanonicalIdentifier $distributorId,
        public CanonicalIdentifier $shopId,
    ) {}

    public static function from(
        CanonicalIdentifier $firstId,
        BusinessKind $firstKind,
        CanonicalIdentifier $secondId,
        BusinessKind $secondKind,
    ): self {
        if ($firstId->value === $secondId->value) {
            throw new InvalidArgumentException('A mapping requires two distinct eligible endpoints.');
        }

        if ($firstKind === BusinessKind::Distributor && $secondKind === BusinessKind::Shop) {
            return new self($firstId, $secondId);
        }

        if ($firstKind === BusinessKind::Shop && $secondKind === BusinessKind::Distributor) {
            return new self($secondId, $firstId);
        }

        throw new InvalidArgumentException('A mapping requires one Distributor and one Shop.');
    }

    public function sameAs(self $other): bool
    {
        return $this->distributorId->value === $other->distributorId->value &&
            $this->shopId->value === $other->shopId->value;
    }
}
