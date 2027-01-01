<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Verified backup qualification facts; unknown facts remain explicitly unresolved. */
final readonly class BackupRecoveryManifestEvidence
{
    public function __construct(
        public ?bool $databaseAndObjectMetadataCovered,
        public ?bool $configurationReferencesCovered,
        public ?bool $auditIntegrityCovered,
        public ?bool $keyRecoveryQualified,
        public ?bool $manifestIntegrityVerified,
        public ?bool $registeredRecoveryCapabilityQualified,
        public ?bool $holdsAndEvidenceMetadataPreserved,
        public ?bool $expiryAndHoldRulesResolved,
    ) {}

    public function passes(): bool
    {
        return $this->databaseAndObjectMetadataCovered === true
            && $this->configurationReferencesCovered === true
            && $this->auditIntegrityCovered === true
            && $this->keyRecoveryQualified === true
            && $this->manifestIntegrityVerified === true
            && $this->registeredRecoveryCapabilityQualified === true
            && $this->holdsAndEvidenceMetadataPreserved === true
            && $this->expiryAndHoldRulesResolved === true;
    }
}
