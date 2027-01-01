<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Current request-scope and export-protection facts resolved by existing contracts. */
final readonly class ArchiveExportEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $archiveId,
        public string $manifestFingerprint,
        public int $expectedArchiveVersion,
        public string $purpose,
        public ?bool $archiveQualified,
        public ?bool $generationAuthorityCurrent,
        public ?bool $scopeAndTenantAuthorized,
        public ?bool $retentionAndHoldChecked,
        public ?bool $classificationAndDependenciesChecked,
        public ?bool $temporaryPackageProtectionAvailable,
        public ?bool $auditAvailable,
    ) {}

    public function passesFor(
        CanonicalIdentifier $operationId,
        ArchiveManifest $archive,
        int $expectedArchiveVersion,
        string $purpose,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->archiveId->value === $archive->archiveId->value
            && hash_equals($this->manifestFingerprint, $archive->fingerprint())
            && $this->expectedArchiveVersion === $expectedArchiveVersion
            && $this->purpose === $purpose
            && $this->archiveQualified === true
            && $this->generationAuthorityCurrent === true
            && $this->scopeAndTenantAuthorized === true
            && $this->retentionAndHoldChecked === true
            && $this->classificationAndDependenciesChecked === true
            && $this->temporaryPackageProtectionAvailable === true
            && $this->auditAvailable === true;
    }
}
