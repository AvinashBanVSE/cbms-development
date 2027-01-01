<?php

declare(strict_types=1);

namespace App\Application\Security;

use App\Shared\Identity\CanonicalIdentifier;

/** Safe current projection of one User-bound Mobile activation. */
final readonly class MobileActivationRecord
{
    public function __construct(
        public CanonicalIdentifier $id,
        public CanonicalIdentifier $userId,
        public string $instanceKey,
        public int $generation,
    ) {}
}
