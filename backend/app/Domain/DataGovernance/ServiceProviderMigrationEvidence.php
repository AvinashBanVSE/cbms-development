<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Resolved evidence from the owning identity, commercial, data and access contracts. */
final readonly class ServiceProviderMigrationEvidence
{
    public function __construct(
        public ?bool $completeAuthorizedScopeInventoried,
        public ?bool $businessIdentityOwnershipAndTenantRightsPreserved,
        public ?bool $structureRelationshipsAndHistoryPreserved,
        public ?bool $dataFilesConfigurationAndDependenciesVerified,
        public ?bool $currentMigrationAuthorityVerified,
        public ?bool $commercialContinuityVerified,
        public ?bool $destinationCapacityVerified,
        public ?bool $financialProvenancePreserved,
        public ?bool $pendingOperationsReconciled,
        public ?bool $destinationProviderEligible,
        public ?bool $hostBrandAndRoutingRevalidated,
        public ?bool $formerProviderAccessFenced,
    ) {}

    public function isReady(): bool
    {
        return $this->completeAuthorizedScopeInventoried === true
            && $this->businessIdentityOwnershipAndTenantRightsPreserved === true
            && $this->structureRelationshipsAndHistoryPreserved === true
            && $this->dataFilesConfigurationAndDependenciesVerified === true
            && $this->currentMigrationAuthorityVerified === true
            && $this->commercialContinuityVerified === true
            && $this->destinationCapacityVerified === true
            && $this->financialProvenancePreserved === true
            && $this->pendingOperationsReconciled === true
            && $this->destinationProviderEligible === true
            && $this->hostBrandAndRoutingRevalidated === true
            && $this->formerProviderAccessFenced === true;
    }
}
