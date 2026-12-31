<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;

/** Combines independently attributable file and database usage without substituting physical infrastructure metrics. */
final readonly class DatabaseObjectStorageUsageReader implements ObjectStorageUsageReader
{
    public function __construct(
        private ObjectStorageLogicalFileUsageReader $files,
        private ObjectStorageLogicalDatabaseUsageReader $database,
    ) {}

    public function forContext(
        string $contextKind,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): ObjectStorageUsageSnapshot {
        $fileBytes = $this->files->forContext($contextKind, $context, $actor, $reason);
        $databaseMeasurement = $this->database->forContext($contextKind, $context, $actor, $reason);

        return new ObjectStorageUsageSnapshot(
            $fileBytes,
            $databaseMeasurement->logicalBytes,
            $databaseMeasurement,
        );
    }
}
