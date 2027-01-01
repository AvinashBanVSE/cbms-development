<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Scoped change evidence resolved by the existing authorization and review contracts. */
final readonly class PreservationHoldAmendmentEvidence
{
    public function __construct(
        public CanonicalIdentifier $amendmentId,
        public CanonicalIdentifier $holdId,
        public int $expectedHoldVersion,
        public PreservationHoldScope $previousScope,
        public PreservationHoldScope $newScope,
        public PreservationHoldScopeChange $change,
        public string $reasonReference,
        public DateTimeImmutable $effectiveAt,
        public ?bool $currentAuthorityVerified,
        public ?bool $activeHoldVerified,
        public ?bool $affectedRecordsReviewed,
        public bool $approvalRequired,
        public ?bool $applicableApprovalSatisfied,
        public ?bool $scopeContextAuthorized,
        public ?bool $changeClassificationVerified,
        public ?bool $broadeningBoundedAndJustified,
        public ?bool $mandatoryAuditAvailable,
        public ?string $applicableApprovalReference = null,
    ) {}

    public function appliesTo(
        CanonicalIdentifier $amendmentId,
        CanonicalIdentifier $holdId,
        int $expectedHoldVersion,
        PreservationHoldScope $previousScope,
        PreservationHoldScope $newScope,
        PreservationHoldScopeChange $change,
        string $reasonReference,
        DateTimeImmutable $effectiveAt,
    ): bool {
        return $this->amendmentId->value === $amendmentId->value
            && $this->holdId->value === $holdId->value
            && $this->expectedHoldVersion === $expectedHoldVersion
            && self::sameScope($this->previousScope, $previousScope)
            && self::sameScope($this->newScope, $newScope)
            && $this->change === $change
            && $this->reasonReference === $reasonReference
            && $this->effectiveAt == $effectiveAt;
    }

    private static function sameScope(PreservationHoldScope $left, PreservationHoldScope $right): bool
    {
        return $left->kind === $right->kind
            && $left->context === $right->context
            && $left->stableReference === $right->stableReference
            && $left->coverageMode === $right->coverageMode
            && $left->dynamicCoverageContractReference === $right->dynamicCoverageContractReference;
    }

    public function hasValidApprovalEvidence(): bool
    {
        return $this->approvalRequired
            ? ($this->applicableApprovalSatisfied === true && self::isSafeReference($this->applicableApprovalReference))
            : ($this->applicableApprovalSatisfied !== true && $this->applicableApprovalReference === null);
    }

    private static function isSafeReference(?string $reference): bool
    {
        return $reference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
