<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Read-only retention, dependency, hold and legal-review results for one backup pair. */
final readonly class BackupRecoveryRetirementEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $backupManifestFingerprint,
        public CanonicalIdentifier $replacementBackupId,
        public string $replacementManifestFingerprint,
        public string $retentionDecisionEvidenceReference,
        public string $dependencyChainEvidenceReference,
        public string $holdAndLegalReviewEvidenceReference,
        public string $retirementAuditEvidenceReference,
        public ?bool $retentionDeadlineReached,
        public ?bool $replacementCoverageVerified,
        public ?bool $retainedDependencyChainsRecoverable,
        public ?PreservationHoldCoverage $holdCoverage,
        public ?bool $legalRequirementsChecked,
    ) {}

    public function passesFor(
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $backup,
        BackupRecoveryManifest $replacementBackup,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->backupId->value === $backup->backupId->value
            && hash_equals($this->backupManifestFingerprint, $backup->fingerprint())
            && $this->replacementBackupId->value === $replacementBackup->backupId->value
            && hash_equals($this->replacementManifestFingerprint, $replacementBackup->fingerprint())
            && self::isSafeRequiredReference($this->retentionDecisionEvidenceReference)
            && self::isSafeRequiredReference($this->dependencyChainEvidenceReference)
            && self::isSafeRequiredReference($this->holdAndLegalReviewEvidenceReference)
            && self::isSafeRequiredReference($this->retirementAuditEvidenceReference)
            && $this->retentionDeadlineReached === true
            && $this->replacementCoverageVerified === true
            && $this->retainedDependencyChainsRecoverable === true
            && $this->holdCoverage === PreservationHoldCoverage::Clear
            && $this->legalRequirementsChecked === true;
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
