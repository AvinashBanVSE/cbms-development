<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

/** Revalidated recipient and package facts for the actual download boundary. */
final readonly class CustomerExportDownloadEvidence
{
    public function __construct(
        public ?bool $recipientAuthorityCurrent,
        public ?bool $scopeAndContextCurrent,
        public ?bool $classificationAndDisclosureAllowed,
        public ?bool $packageAvailableAndUnexpired,
        public ?bool $auditAvailable,
    ) {}

    public function passes(): bool
    {
        return $this->recipientAuthorityCurrent === true
            && $this->scopeAndContextCurrent === true
            && $this->classificationAndDisclosureAllowed === true
            && $this->packageAvailableAndUnexpired === true
            && $this->auditAvailable === true;
    }
}
