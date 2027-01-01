<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageRetrievedContent;

/** Exact verified export bytes paired with the actual download operation evidence. */
final readonly class VerifiedCustomerExportDownloadResult
{
    public function __construct(
        public ObjectStorageRetrievedContent $content,
        public CustomerExportDownloadEvidence $evidence,
    ) {}
}
