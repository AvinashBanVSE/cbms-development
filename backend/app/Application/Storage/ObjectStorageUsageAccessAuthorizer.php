<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;

/** Context-level authorization boundary for aggregate storage usage reads. */
interface ObjectStorageUsageAccessAuthorizer
{
    public function authorize(
        string $contextKind,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): void;
}
