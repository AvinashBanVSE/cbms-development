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
        public string $objectivesEvidenceReference,
        public CanonicalIdentifier $operationalPlanId,
        public string $operationalPlanFingerprint,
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
            || preg_match('/^[a-f0-9]{64}$/D', $operationalPlanFingerprint) !== 1
            || ! self::isSafeRequiredReference($objectivesEvidenceReference)
            || ! self::isSafeRequiredReference($scopeReference)
            || min($measuredRpoSeconds, $measuredRtoSeconds, $approvedRpoSeconds, $approvedRtoSeconds) < 0) {
            throw new InvalidArgumentException('Backup recovery exercise evidence is unavailable.');
        }
    }

    public static function record(
        CanonicalIdentifier $exerciseId,
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $source,
        BackupRecoveryObjectives $objectives,
        BackupRecoveryOperationalPlanMetadata $operationalPlan,
        DateTimeImmutable $performedAt,
        int $measuredRpoSeconds,
        int $measuredRtoSeconds,
        ?bool $integrityVerified,
        ?bool $tenantAndIdentityContinuityVerified,
        ?bool $historyAndLedgerReconciled,
        ?bool $currentFencesAndHoldsApplied,
        ?bool $externalEffectsInhibited,
        ?bool $actualOutcomeRecorded,
    ): self {
        if (! $source->isQualified() || $source->verification === null
            || $performedAt < $source->verification->verifiedAt
            || ($source->expiresAt !== null && $performedAt >= $source->expiresAt)) {
            throw new InvalidArgumentException('Backup recovery exercise source is not qualified.');
        }
        if (! $objectives->passesFor($source->scopeReference)) {
            throw new InvalidArgumentException('Backup recovery objectives are not approved for this source.');
        }
        if (! $operationalPlan->appliesTo($source->scopeReference, $objectives->approvalEvidenceReference)) {
            throw new InvalidArgumentException('Backup recovery operational plan is not bound to this source.');
        }

        return new self(
            $exerciseId,
            $operationId,
            $source->backupId,
            $source->fingerprint(),
            $objectives->approvalEvidenceReference,
            $operationalPlan->planId,
            $operationalPlan->fingerprint(),
            $source->scopeReference,
            $performedAt,
            $measuredRpoSeconds,
            $measuredRtoSeconds,
            $objectives->approvedRpoSeconds,
            $objectives->approvedRtoSeconds,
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

    private static function isSafeRequiredReference(string $reference): bool
    {
        return trim($reference) !== '' && preg_match('/\p{Cc}/u', $reference) === 0;
    }
}
