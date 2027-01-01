<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Current safety reconciliation facts required before a backup can be staged. */
final readonly class BackupRestoreSafetyEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $manifestFingerprint,
        public string $destinationContext,
        public int $expectedTargetVersion,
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

    public function passesFor(
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $source,
        string $destinationContext,
        int $expectedTargetVersion,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->backupId->value === $source->backupId->value
            && hash_equals($this->manifestFingerprint, $source->fingerprint())
            && $this->destinationContext === $destinationContext
            && $this->expectedTargetVersion === $expectedTargetVersion
            && $this->recoveryAuthorityCurrent === true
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
