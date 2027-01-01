<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Authorization, scope and audit facts from their existing owning contracts. */
final readonly class PreservationHoldCreationEvidence
{
    public function __construct(
        public CanonicalIdentifier $holdId,
        public string $caseReference,
        public string $reasonReference,
        public string $purposeReference,
        public string $jurisdictionReference,
        public PreservationHoldScope $scope,
        public DateTimeImmutable $effectiveAt,
        public DateTimeImmutable $reviewAt,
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
        public string $mandatoryAuditEvidenceReference,
        public ?string $ordinaryApprovalReference = null,
        public ?string $urgentProtectiveContractReference = null,
    ) {}

    public function permitsEffectiveHoldFor(
        CanonicalIdentifier $holdId,
        string $caseReference,
        string $reasonReference,
        string $purposeReference,
        string $jurisdictionReference,
        PreservationHoldScope $scope,
        DateTimeImmutable $effectiveAt,
        DateTimeImmutable $reviewAt,
    ): bool {
        return $this->holdId->value === $holdId->value
            && $this->caseReference === $caseReference
            && $this->reasonReference === $reasonReference
            && $this->purposeReference === $purposeReference
            && $this->jurisdictionReference === $jurisdictionReference
            && self::sameScope($this->scope, $scope)
            && $this->effectiveAt == $effectiveAt
            && $this->reviewAt == $reviewAt
            && $this->actorAuthorityVerified === true
            && $this->lawfulPurposeVerified === true
            && ($this->ordinaryApprovalSatisfied === true
                ? self::isSafeRequiredReference($this->ordinaryApprovalReference)
                : $this->ordinaryApprovalReference === null)
            && ($this->urgentProtectiveContractVerified === true
                ? self::isSafeRequiredReference($this->urgentProtectiveContractReference)
                : $this->urgentProtectiveContractReference === null)
            && ($this->ordinaryApprovalSatisfied === true || $this->urgentProtectiveContractVerified === true)
            && (! $this->crossContextAuthorizationRequired || $this->crossContextAuthorityVerified === true)
            && (! $this->scopeIsBroad || $this->broadScopeJustifiedAndBounded === true)
            && ($scope->coverageMode !== PreservationHoldCoverageMode::RegisteredDynamic
                || $this->registeredDynamicCoverageVerified === true)
            && $this->reviewDateVerified === true
            && $this->mandatoryAuditAvailable === true
            && self::isSafeRequiredReference($this->mandatoryAuditEvidenceReference);
    }

    private static function isSafeRequiredReference(?string $reference): bool
    {
        return $reference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }

    private static function sameScope(PreservationHoldScope $left, PreservationHoldScope $right): bool
    {
        return $left->kind === $right->kind
            && $left->context === $right->context
            && $left->stableReference === $right->stableReference
            && $left->coverageMode === $right->coverageMode
            && $left->dynamicCoverageContractReference === $right->dynamicCoverageContractReference;
    }
}
