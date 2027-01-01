<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Shared\Identity\CanonicalIdentifier;

/** Revalidated recipient and package facts for the actual download boundary. */
final readonly class CustomerExportDownloadEvidence
{
    public function __construct(
        public CanonicalIdentifier $downloadOperationId,
        public CanonicalIdentifier $packageId,
        public CanonicalIdentifier $recipientId,
        public CanonicalIdentifier $contextId,
        public string $scopeReference,
        public string $manifestFingerprint,
        public string $fileId,
        public ObjectStorageReference $objectReference,
        public int $objectVersion,
        public ?bool $recipientAuthorityCurrent,
        public ?bool $scopeAndContextCurrent,
        public ?bool $classificationAndDisclosureAllowed,
        public ?bool $packageAvailableAndUnexpired,
        public ?bool $auditAvailable,
        public ?string $auditEvidenceReference,
    ) {}

    public function passesFor(
        CustomerExportManifest $manifest,
        CustomerExportFile $file,
        ObjectStorageAccessRequest $access,
        CanonicalIdentifier $downloadOperationId,
    ): bool {
        return $this->downloadOperationId->value === $downloadOperationId->value
            && $this->packageId->value === $manifest->packageId->value
            && $this->recipientId->value === $access->actor->value
            && $this->contextId->value === $access->context->value
            && $this->scopeReference === $manifest->scopeReference
            && hash_equals($this->manifestFingerprint, $manifest->fingerprint())
            && $this->fileId === $file->fileId
            && $this->objectReference->key() === $file->objectReferenceForAuthorizedRetrieval()->key()
            && $this->objectVersion === $file->objectVersion
            && $access->reference->key() === $file->objectReferenceForAuthorizedRetrieval()->key()
            && $access->purpose === 'customer_export'
            && $this->recipientAuthorityCurrent === true
            && $this->scopeAndContextCurrent === true
            && $this->classificationAndDisclosureAllowed === true
            && $this->packageAvailableAndUnexpired === true
            && $this->auditAvailable === true
            && $this->auditEvidenceReference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->auditEvidenceReference) === 1;
    }
}
