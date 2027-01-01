<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

/** Recipient-safe file metadata with no object locator. */
final readonly class CustomerExportFileDisclosure
{
    public function __construct(
        public string $fileId,
        public int $objectVersion,
        public int $contentLength,
        public string $sha256,
        public string $provenanceReference,
        public bool $encrypted,
    ) {}
}
