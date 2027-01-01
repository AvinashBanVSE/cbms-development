<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Application\Storage\ObjectStorageReference;
use InvalidArgumentException;

/** One exact generated export file; the provider object reference is never recipient-facing. */
final readonly class CustomerExportFile
{
    public function __construct(
        public string $fileId,
        private ObjectStorageReference $objectReference,
        public int $objectVersion,
        public int $contentLength,
        public string $sha256,
        public string $provenanceReference,
        public bool $encrypted,
        private string $encryptionKeyReference,
    ) {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $fileId) !== 1
            || $objectVersion < 1
            || $contentLength < 0
            || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $provenanceReference) !== 1
            || ! $encrypted
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $encryptionKeyReference) !== 1) {
            throw new InvalidArgumentException('Customer export file evidence is unavailable.');
        }
    }

    public function objectReferenceForAuthorizedRetrieval(): ObjectStorageReference
    {
        return $this->objectReference;
    }

    public function encryptionKeyReferenceForInternalVerification(): string
    {
        return $this->encryptionKeyReference;
    }
}
