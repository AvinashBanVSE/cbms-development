<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Scoped change evidence resolved by the existing authorization and review contracts. */
final readonly class PreservationHoldAmendmentEvidence
{
    public function __construct(
        public ?bool $currentAuthorityVerified,
        public ?bool $activeHoldVerified,
        public ?bool $affectedRecordsReviewed,
        public bool $approvalRequired,
        public ?bool $applicableApprovalSatisfied,
        public ?bool $scopeContextAuthorized,
        public ?bool $changeClassificationVerified,
        public ?bool $broadeningBoundedAndJustified,
        public ?bool $mandatoryAuditAvailable,
    ) {}
}
