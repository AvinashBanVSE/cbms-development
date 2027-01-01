<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Actual failure and continuity facts for a backup or verification attempt. */
final readonly class BackupRecoveryFailureEvidence
{
    public function __construct(
        public CanonicalIdentifier $failedAttemptOperationId,
        public CanonicalIdentifier $priorBackupId,
        public string $priorManifestFingerprint,
        public string $failureOutcomeEvidenceReference,
        public string $coverageGapEvidenceReference,
        public string $operationsAlertEvidenceReference,
        public string $failureAuditReference,
        public ?bool $attemptOutcomeDefinitivelyFailed,
        public ?bool $priorCoverageStillRecoverable,
        public ?bool $coverageGapRecorded,
        public ?bool $authorizedOperationsAlertAvailable,
        public ?bool $failureAuditAvailable,
    ) {}

    public function passesFor(
        CanonicalIdentifier $failedAttemptOperationId,
        BackupRecoveryManifest $priorQualifiedBackup,
    ): bool {
        return $this->failedAttemptOperationId->value === $failedAttemptOperationId->value
            && $this->priorBackupId->value === $priorQualifiedBackup->backupId->value
            && hash_equals($this->priorManifestFingerprint, $priorQualifiedBackup->fingerprint())
            && self::isSafeRequiredReference($this->failureOutcomeEvidenceReference)
            && self::isSafeRequiredReference($this->coverageGapEvidenceReference)
            && self::isSafeRequiredReference($this->operationsAlertEvidenceReference)
            && self::isSafeRequiredReference($this->failureAuditReference)
            && $this->attemptOutcomeDefinitivelyFailed === true
            && $this->priorCoverageStillRecoverable === true
            && $this->coverageGapRecorded === true
            && $this->authorizedOperationsAlertAvailable === true
            && $this->failureAuditAvailable === true;
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return trim($reference) !== '' && preg_match('/\p{Cc}/u', $reference) === 0;
    }
}
