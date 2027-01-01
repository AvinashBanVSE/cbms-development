<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Verified backup qualification facts, including Group 13 13.09.R03 and R07 boundaries; unknown facts remain unresolved. */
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
        public ?bool $independentFailureDomainQualified,
        public ?bool $separateAdministrativeBoundaryQualified,
        public ?bool $approvedRecoveryRegionQualified,
        public ?bool $consistentCutoffAndDependencyChainVerified,
    ) {}

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->databaseAndObjectMetadataCovered,
            $this->configurationReferencesCovered,
            $this->auditIntegrityCovered,
            $this->keyRecoveryQualified,
            $this->manifestIntegrityVerified,
            $this->registeredRecoveryCapabilityQualified,
            $this->holdsAndEvidenceMetadataPreserved,
            $this->expiryAndHoldRulesResolved,
            $this->independentFailureDomainQualified,
            $this->separateAdministrativeBoundaryQualified,
            $this->approvedRecoveryRegionQualified,
            $this->consistentCutoffAndDependencyChainVerified,
        ], JSON_THROW_ON_ERROR));
    }

    public function passes(): bool
    {
        return $this->databaseAndObjectMetadataCovered === true
            && $this->configurationReferencesCovered === true
            && $this->auditIntegrityCovered === true
            && $this->keyRecoveryQualified === true
            && $this->manifestIntegrityVerified === true
            && $this->registeredRecoveryCapabilityQualified === true
            && $this->holdsAndEvidenceMetadataPreserved === true
            && $this->expiryAndHoldRulesResolved === true
            && $this->independentFailureDomainQualified === true
            && $this->separateAdministrativeBoundaryQualified === true
            && $this->approvedRecoveryRegionQualified === true
            && $this->consistentCutoffAndDependencyChainVerified === true;
    }
}
