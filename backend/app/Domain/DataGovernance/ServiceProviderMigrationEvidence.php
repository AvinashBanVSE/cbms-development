<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Resolved owning-contract evidence, including Group 15 SUP.R041-R042 continuity. */
final readonly class ServiceProviderMigrationEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $organizationId,
        public CanonicalIdentifier $sourceProviderId,
        public CanonicalIdentifier $destinationProviderId,
        public int $expectedRelationshipVersion,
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
        public ?bool $supportTicketIdentityConversationAndSlaHistoryPreserved,
        public ?bool $eligibleSupportTicketsAndHandoverScopeVerified,
        public ?bool $providerResponsibilityIntervalsPreserved,
        public ?bool $supportPendingWorkRevalidated,
        public ?bool $restrictedSupportDataExcludedFromHandover,
        public string $migrationContinuityEvidenceReference,
        public string $mandatoryAuditEvidenceReference,
    ) {}

    public function isReadyFor(
        CanonicalIdentifier $operationId,
        CanonicalIdentifier $organizationId,
        CanonicalIdentifier $sourceProviderId,
        CanonicalIdentifier $destinationProviderId,
        int $expectedRelationshipVersion,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->organizationId->value === $organizationId->value
            && $this->sourceProviderId->value === $sourceProviderId->value
            && $this->destinationProviderId->value === $destinationProviderId->value
            && $this->expectedRelationshipVersion === $expectedRelationshipVersion
            && self::isSafeRequiredReference($this->migrationContinuityEvidenceReference)
            && self::isSafeRequiredReference($this->mandatoryAuditEvidenceReference)
            && $this->passesContinuityGates();
    }

    private function passesContinuityGates(): bool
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
            && $this->formerProviderAccessFenced === true
            && $this->supportTicketIdentityConversationAndSlaHistoryPreserved === true
            && $this->eligibleSupportTicketsAndHandoverScopeVerified === true
            && $this->providerResponsibilityIntervalsPreserved === true
            && $this->supportPendingWorkRevalidated === true
            && $this->restrictedSupportDataExcludedFromHandover === true;
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
