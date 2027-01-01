<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Current safety reconciliation facts required before a backup can be staged. */
final readonly class BackupRestoreSafetyEvidence
{
    public function __construct(
        public ?bool $recoveryAuthorityCurrent,
        public ?bool $independentRevocationAndDisposalFencesReconciled,
        public ?bool $currentRestrictionsAndHoldsApplied,
        public ?bool $pendingExternalOperationsReplaySuppressed,
        public ?bool $historyAuditAndLedgerReconciled,
        public ?bool $tenantIdentityAndOwnershipPreserved,
        public ?bool $sideEffectsInhibited,
        public ?bool $targetConflictChecked,
        public ?bool $auditAvailable,
    ) {}

    public function passes(): bool
    {
        return $this->recoveryAuthorityCurrent === true
            && $this->independentRevocationAndDisposalFencesReconciled === true
            && $this->currentRestrictionsAndHoldsApplied === true
            && $this->pendingExternalOperationsReplaySuppressed === true
            && $this->historyAuditAndLedgerReconciled === true
            && $this->tenantIdentityAndOwnershipPreserved === true
            && $this->sideEffectsInhibited === true
            && $this->targetConflictChecked === true
            && $this->auditAvailable === true;
    }
}
