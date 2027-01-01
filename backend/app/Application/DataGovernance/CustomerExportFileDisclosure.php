<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use InvalidArgumentException;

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
    ) {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $fileId) !== 1
            || $objectVersion < 1
            || $contentLength < 0
            || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $provenanceReference) !== 1
            || ! $encrypted) {
            throw new InvalidArgumentException('Customer export file disclosure is unavailable.');
        }
    }
}
