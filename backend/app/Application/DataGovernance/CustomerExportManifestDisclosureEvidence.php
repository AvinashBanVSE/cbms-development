<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

/** Fresh authority and safe-granularity facts for an export manifest metadata view. */
final readonly class CustomerExportManifestDisclosureEvidence
{
    public function __construct(
        public ?bool $metadataReadAuthorityCurrent,
        public ?bool $recipientContextCurrent,
        public ?bool $scopeCurrent,
        public ?bool $classificationAndDisclosureAllowed,
        public ?bool $detailGranularitySafe,
        public ?bool $auditAvailable,
    ) {}

    public function passes(): bool
    {
        return $this->metadataReadAuthorityCurrent === true
            && $this->recipientContextCurrent === true
            && $this->scopeCurrent === true
            && $this->classificationAndDisclosureAllowed === true
            && $this->detailGranularitySafe === true
            && $this->auditAvailable === true;
    }
}
