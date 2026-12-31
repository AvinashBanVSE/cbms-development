<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;

/** Reads approved, attributable logical database measurement evidence; physical size cannot satisfy this contract. */
interface ObjectStorageLogicalDatabaseUsageReader
{
    /** Preserve the authoritative policy, source and measurement evidence with its byte count. */
    public function forContext(
        string $contextKind,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): ObjectStorageLogicalDatabaseUsageEvidence;
}
