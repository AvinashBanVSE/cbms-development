<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Current request-scope and export-protection facts resolved by existing contracts. */
final readonly class ArchiveExportEvidence
{
    public function __construct(
        public ?bool $archiveQualified,
        public ?bool $generationAuthorityCurrent,
        public ?bool $scopeAndTenantAuthorized,
        public ?bool $retentionAndHoldChecked,
        public ?bool $classificationAndDependenciesChecked,
        public ?bool $temporaryPackageProtectionAvailable,
        public ?bool $auditAvailable,
    ) {}

    public function passes(): bool
    {
        return $this->archiveQualified === true
            && $this->generationAuthorityCurrent === true
            && $this->scopeAndTenantAuthorized === true
            && $this->retentionAndHoldChecked === true
            && $this->classificationAndDependenciesChecked === true
            && $this->temporaryPackageProtectionAvailable === true
            && $this->auditAvailable === true;
    }
}
