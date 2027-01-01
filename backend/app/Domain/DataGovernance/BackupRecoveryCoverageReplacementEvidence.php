<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Independent verification that a same-scope replacement preserves recovery coverage. */
final readonly class BackupRecoveryCoverageReplacementEvidence
{
    public function __construct(
        public string $failedAttemptEvidenceReference,
        public string $coverageGapEvidenceReference,
        public string $priorManifestFingerprint,
        public string $replacementManifestFingerprint,
        public string $replacementCoverageEvidenceReference,
        public string $dependencyChainEvidenceReference,
        public string $holdAndLegalReviewEvidenceReference,
        public ?bool $replacementCoverageVerified,
        public ?bool $retainedDependencyChainRecoverable,
        public ?bool $holdsAndLegalRequirementsChecked,
        public ?bool $replacementAuditAvailable,
    ) {}

    public function passesFor(
        BackupRecoveryFailurePlan $failurePlan,
        BackupRecoveryManifest $replacementBackup,
    ): bool {
        return $this->failedAttemptEvidenceReference === $failurePlan->failureOutcomeEvidenceReference
            && $this->coverageGapEvidenceReference === $failurePlan->coverageGapEvidenceReference
            && hash_equals($this->priorManifestFingerprint, $failurePlan->priorManifestFingerprint)
            && hash_equals($this->replacementManifestFingerprint, $replacementBackup->fingerprint())
            && self::isSafeRequiredReference($this->replacementCoverageEvidenceReference)
            && self::isSafeRequiredReference($this->dependencyChainEvidenceReference)
            && self::isSafeRequiredReference($this->holdAndLegalReviewEvidenceReference)
            && $this->replacementCoverageVerified === true
            && $this->retainedDependencyChainRecoverable === true
            && $this->holdsAndLegalRequirementsChecked === true
            && $this->replacementAuditAvailable === true;
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return trim($reference) !== '' && preg_match('/\p{Cc}/u', $reference) === 0;
    }
}
