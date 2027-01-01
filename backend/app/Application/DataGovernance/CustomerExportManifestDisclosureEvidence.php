<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\CustomerExportManifest;
use App\Shared\Identity\CanonicalIdentifier;

/** Fresh authority and safe-granularity facts for an export manifest metadata view. */
final readonly class CustomerExportManifestDisclosureEvidence
{
    public function __construct(
        public CanonicalIdentifier $packageId,
        public string $authorizedContext,
        public string $scopeReference,
        public string $manifestFingerprint,
        public ?bool $metadataReadAuthorityCurrent,
        public ?bool $recipientContextCurrent,
        public ?bool $scopeCurrent,
        public ?bool $classificationAndDisclosureAllowed,
        public ?bool $detailGranularitySafe,
        public ?bool $auditAvailable,
    ) {}

    public function passesFor(CustomerExportManifest $manifest): bool
    {
        return $this->packageId->value === $manifest->packageId->value
            && $this->authorizedContext === $manifest->authorizedContext
            && $this->scopeReference === $manifest->scopeReference
            && hash_equals($this->manifestFingerprint, $manifest->fingerprint())
            && $this->metadataReadAuthorityCurrent === true
            && $this->recipientContextCurrent === true
            && $this->scopeCurrent === true
            && $this->classificationAndDisclosureAllowed === true
            && $this->detailGranularitySafe === true
            && $this->auditAvailable === true;
    }
}
