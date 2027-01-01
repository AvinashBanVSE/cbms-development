<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Failure handling preserves the last qualified recovery set and never claims success. */
final readonly class BackupRecoveryFailurePlan
{
    public function __construct(
        public CanonicalIdentifier $failedAttemptOperationId,
        public CanonicalIdentifier $priorBackupId,
        public string $priorManifestFingerprint,
        public string $priorScopeReference,
        public DateTimeImmutable $priorBackupCutoff,
        public string $failureOutcomeEvidenceReference,
        public string $coverageGapEvidenceReference,
        public string $operationsAlertEvidenceReference,
        public string $failureAuditReference,
        public bool $retainPriorCoverage,
        public bool $alertAuthorizedOperations,
        public bool $replacementCoverageRequired,
        public bool $failedAttemptIsNotQualifiedBackup,
        public ?CanonicalIdentifier $replacementBackupId = null,
        public ?string $replacementManifestFingerprint = null,
        public ?string $replacementCoverageGapEvidenceReference = null,
        public ?string $replacementCoverageEvidenceReference = null,
        public ?string $replacementDependencyChainEvidenceReference = null,
        public ?string $replacementHoldReviewEvidenceReference = null,
        public bool $replacementCoverageVerified = false,
    ) {}
}
