<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Read-only retirement preflight; common disposal work and verified destruction remain separate. */
final readonly class BackupRecoveryRetirementPlan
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
        public bool $commonDisposalGovernanceRequired,
        public bool $actualDestructionVerificationRequired,
        public bool $destructionPerformed,
    ) {}
}
