<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Shared\Identity\CanonicalIdentifier;

/** Revalidated recipient and package facts for the actual download boundary. */
final readonly class CustomerExportDownloadEvidence
{
    public function __construct(
        public CanonicalIdentifier $packageId,
        public CanonicalIdentifier $recipientId,
        public CanonicalIdentifier $contextId,
        public string $scopeReference,
        public ?bool $recipientAuthorityCurrent,
        public ?bool $scopeAndContextCurrent,
        public ?bool $classificationAndDisclosureAllowed,
        public ?bool $packageAvailableAndUnexpired,
        public ?bool $auditAvailable,
    ) {}

    public function passesFor(CustomerExportManifest $manifest, ObjectStorageAccessRequest $access): bool
    {
        return $this->packageId->value === $manifest->packageId->value
            && $this->recipientId->value === $access->actor->value
            && $this->contextId->value === $access->context->value
            && $this->scopeReference === $manifest->scopeReference
            && $this->recipientAuthorityCurrent === true
            && $this->scopeAndContextCurrent === true
            && $this->classificationAndDisclosureAllowed === true
            && $this->packageAvailableAndUnexpired === true
            && $this->auditAvailable === true;
    }
}
