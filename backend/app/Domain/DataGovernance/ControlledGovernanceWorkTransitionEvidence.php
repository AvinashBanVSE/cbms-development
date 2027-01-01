<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Exact transition evidence; unknown facts remain false or null and fail closed. */
final readonly class ControlledGovernanceWorkTransitionEvidence
{
    public function __construct(
        public ?bool $currentAuthorityVerified = null,
        public ?bool $currentOperationGatesPass = null,
        public ?bool $atomicClaimAndFenceEstablished = null,
        public ?bool $safeCheckpointEstablished = null,
        public ?bool $priorEffectsAccountedFor = null,
        public ?bool $noUnaccountedExecution = null,
        public ?bool $recoveryEligible = null,
        public ?bool $noDuplicateExternalEffect = null,
        public ?bool $materializedOrUncertainOutcomeExists = null,
        public ?bool $safeStopEstablished = null,
        public ?bool $cancellationAuthorized = null,
        public ?bool $validityExpired = null,
        public ?bool $outcomeReconciled = null,
        public ?bool $completionCriteriaVerified = null,
        public ?bool $definitiveFailure = null,
    ) {}
}
