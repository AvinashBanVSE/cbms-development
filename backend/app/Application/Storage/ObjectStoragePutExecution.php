<?php

declare(strict_types=1);

namespace App\Application\Storage;

/** The confirmed provider result and the scanner evidence that authorized it. */
final readonly class ObjectStoragePutExecution
{
    public function __construct(
        public ObjectStorageOperationResult $operation,
        public ObjectStorageContentScanResult $scan,
    ) {}
}
