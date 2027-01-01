<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Actual isolated restore-exercise evidence compared with supplied service objectives. */
final readonly class BackupRecoveryExercise
{
    private function __construct(
        public CanonicalIdentifier $exerciseId,
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $manifestFingerprint,
        public string $scopeReference,
        public DateTimeImmutable $performedAt,
        public int $measuredRpoSeconds,
        public int $measuredRtoSeconds,
        public int $approvedRpoSeconds,
        public int $approvedRtoSeconds,
        public ?bool $integrityVerified,
        public ?bool $tenantAndIdentityContinuityVerified,
        public ?bool $historyAndLedgerReconciled,
        public ?bool $currentFencesAndHoldsApplied,
        public ?bool $externalEffectsInhibited,
        public ?bool $actualOutcomeRecorded,
    ) {
        if ($exerciseId->value === $operationId->value
            || preg_match('/^[a-f0-9]{64}$/D', $manifestFingerprint) !== 1
            || trim($scopeReference) === ''
            || min($measuredRpoSeconds, $measuredRtoSeconds, $approvedRpoSeconds, $approvedRtoSeconds) < 0) {
            throw new InvalidArgumentException('Backup recovery exercise evidence is unavailable.');
        }
    }

    public static function record(
        CanonicalIdentifier $exerciseId,
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $source,
        DateTimeImmutable $performedAt,
        int $measuredRpoSeconds,
        int $measuredRtoSeconds,
        int $approvedRpoSeconds,
        int $approvedRtoSeconds,
        ?bool $integrityVerified,
        ?bool $tenantAndIdentityContinuityVerified,
        ?bool $historyAndLedgerReconciled,
        ?bool $currentFencesAndHoldsApplied,
        ?bool $externalEffectsInhibited,
        ?bool $actualOutcomeRecorded,
    ): self {
        if (! $source->isQualified() || $source->verification === null
            || $performedAt < $source->verification->verifiedAt) {
            throw new InvalidArgumentException('Backup recovery exercise source is not qualified.');
        }

        return new self(
            $exerciseId,
            $operationId,
            $source->backupId,
            $source->fingerprint(),
            $source->scopeReference,
            $performedAt,
            $measuredRpoSeconds,
            $measuredRtoSeconds,
            $approvedRpoSeconds,
            $approvedRtoSeconds,
            $integrityVerified,
            $tenantAndIdentityContinuityVerified,
            $historyAndLedgerReconciled,
            $currentFencesAndHoldsApplied,
            $externalEffectsInhibited,
            $actualOutcomeRecorded,
        );
    }

    public function meetsApprovedObjectives(): bool
    {
        return $this->measuredRpoSeconds <= $this->approvedRpoSeconds
            && $this->measuredRtoSeconds <= $this->approvedRtoSeconds;
    }

    public function isReadinessEvidence(): bool
    {
        return $this->meetsApprovedObjectives()
            && $this->integrityVerified === true
            && $this->tenantAndIdentityContinuityVerified === true
            && $this->historyAndLedgerReconciled === true
            && $this->currentFencesAndHoldsApplied === true
            && $this->externalEffectsInhibited === true
            && $this->actualOutcomeRecorded === true;
    }
}
