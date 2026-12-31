<?php

declare(strict_types=1);

namespace App\Application\Storage;

/** A provider write becomes an application success only after its version is persisted. */
final readonly class ObjectStorageWriteResult
{
    public function __construct(
        public ObjectStorageOperationResult $operation,
        public ObjectStorageContentScanResult $scan,
        public int $version,
    ) {}
}
