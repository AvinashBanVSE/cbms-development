<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Aggregate usage remains unavailable until its context authorization path is qualified. */
final class FailClosedObjectStorageUsageAccessAuthorizer implements ObjectStorageUsageAccessAuthorizer
{
    public function authorize(
        string $contextKind,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        throw new InvalidArgumentException('Object storage usage authorization unavailable.');
    }
}
