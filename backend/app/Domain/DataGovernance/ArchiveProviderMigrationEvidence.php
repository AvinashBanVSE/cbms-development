<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Resolved evidence from current provider, region, key, hold and continuity contracts. */
final readonly class ArchiveProviderMigrationEvidence
{
    public function __construct(
        public ?bool $migrationAuthorityVerified,
        public ?bool $destinationProviderQualified,
        public ?bool $destinationRegionApproved,
        public ?bool $formatAndSchemaCompatible,
        public ?bool $encryptionAndKeyRecoverable,
        public ?bool $holdsAndRetentionPreserved,
        public ?bool $dependenciesAndManifestEquivalent,
        public ?bool $destinationRetrievalVerified,
        public ?bool $scopeAndLogicalAccountingReconciled,
        public ?bool $mandatoryAuditAvailable,
    ) {}

    public function passes(): bool
    {
        return $this->migrationAuthorityVerified === true
            && $this->destinationProviderQualified === true
            && $this->destinationRegionApproved === true
            && $this->formatAndSchemaCompatible === true
            && $this->encryptionAndKeyRecoverable === true
            && $this->holdsAndRetentionPreserved === true
            && $this->dependenciesAndManifestEquivalent === true
            && $this->destinationRetrievalVerified === true
            && $this->scopeAndLogicalAccountingReconciled === true
            && $this->mandatoryAuditAvailable === true;
    }
}
