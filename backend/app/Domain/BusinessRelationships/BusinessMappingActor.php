<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Actor reference passed after the authoritative authorization boundary. */
final readonly class BusinessMappingActor
{
    private function __construct(
        public ?CanonicalIdentifier $businessId,
        public string $actorReference,
    ) {
        if (trim($actorReference) === '' || mb_strlen($actorReference, 'UTF-8') > 150) {
            throw new InvalidArgumentException('Mapping actor evidence is incomplete.');
        }
    }

    public static function business(CanonicalIdentifier $businessId, string $actorReference): self
    {
        return new self($businessId, $actorReference);
    }

    public static function system(string $actorReference): self
    {
        return new self(null, $actorReference);
    }

    public function isSystem(): bool
    {
        return $this->businessId === null;
    }
}
