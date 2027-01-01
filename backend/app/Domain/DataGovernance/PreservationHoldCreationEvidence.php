<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Authorization, scope and audit facts from their existing owning contracts. */
final readonly class PreservationHoldCreationEvidence
{
    public function __construct(
        public ?bool $actorAuthorityVerified,
        public ?bool $lawfulPurposeVerified,
        public ?bool $ordinaryApprovalSatisfied,
        public ?bool $urgentProtectiveContractVerified,
        public bool $crossContextAuthorizationRequired,
        public ?bool $crossContextAuthorityVerified,
        public bool $scopeIsBroad,
        public ?bool $broadScopeJustifiedAndBounded,
        public ?bool $registeredDynamicCoverageVerified,
        public ?bool $reviewDateVerified,
        public ?bool $mandatoryAuditAvailable,
    ) {}

    public function permitsEffectiveHold(PreservationHoldScope $scope): bool
    {
        return $this->actorAuthorityVerified === true
            && $this->lawfulPurposeVerified === true
            && ($this->ordinaryApprovalSatisfied === true || $this->urgentProtectiveContractVerified === true)
            && (! $this->crossContextAuthorizationRequired || $this->crossContextAuthorityVerified === true)
            && (! $this->scopeIsBroad || $this->broadScopeJustifiedAndBounded === true)
            && ($scope->coverageMode !== PreservationHoldCoverageMode::RegisteredDynamic
                || $this->registeredDynamicCoverageVerified === true)
            && $this->reviewDateVerified === true
            && $this->mandatoryAuditAvailable === true;
    }
}
