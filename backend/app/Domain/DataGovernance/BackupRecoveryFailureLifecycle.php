<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Group 13 13.09.R22; uncertain outcomes remain under reconciliation. */
final class BackupRecoveryFailureLifecycle
{
    public static function plan(
        CanonicalIdentifier $failedAttemptOperationId,
        BackupRecoveryManifest $priorQualifiedBackup,
        BackupRecoveryFailureEvidence $evidence,
    ): BackupRecoveryFailurePlan {
        if ($failedAttemptOperationId->value === $priorQualifiedBackup->backupId->value
            || ! $priorQualifiedBackup->isQualified()
            || ! $evidence->passesFor($failedAttemptOperationId, $priorQualifiedBackup)) {
            throw new InvalidArgumentException('Backup recovery failure is not eligible for closure.');
        }

        return new BackupRecoveryFailurePlan(
            $failedAttemptOperationId,
            $priorQualifiedBackup->backupId,
            $priorQualifiedBackup->fingerprint(),
            $priorQualifiedBackup->scopeReference,
            $priorQualifiedBackup->cutoff,
            $evidence->failureOutcomeEvidenceReference,
            $evidence->coverageGapEvidenceReference,
            $evidence->operationsAlertEvidenceReference,
            $evidence->failureAuditReference,
            true,
            true,
            true,
            true,
        );
    }

    /** Group 13 13.09.R11/R22: prove replacement coverage without releasing the prior set. */
    public static function recordReplacementCoverage(
        BackupRecoveryFailurePlan $failurePlan,
        BackupRecoveryManifest $replacementBackup,
        BackupRecoveryCoverageReplacementEvidence $evidence,
    ): BackupRecoveryFailurePlan {
        if (! $failurePlan->retainPriorCoverage
            || ! $failurePlan->replacementCoverageRequired
            || $failurePlan->replacementCoverageVerified
            || $failurePlan->replacementBackupId !== null
            || ! $replacementBackup->isQualified()
            || $replacementBackup->backupId->value === $failurePlan->priorBackupId->value
            || $replacementBackup->backupId->value === $failurePlan->failedAttemptOperationId->value
            || $replacementBackup->scopeReference !== $failurePlan->priorScopeReference
            || ! $evidence->passesFor($failurePlan, $replacementBackup)) {
            throw new InvalidArgumentException('Replacement backup recovery coverage is not verified.');
        }

        return new BackupRecoveryFailurePlan(
            $failurePlan->failedAttemptOperationId,
            $failurePlan->priorBackupId,
            $failurePlan->priorManifestFingerprint,
            $failurePlan->priorScopeReference,
            $failurePlan->priorBackupCutoff,
            $failurePlan->failureOutcomeEvidenceReference,
            $failurePlan->coverageGapEvidenceReference,
            $failurePlan->operationsAlertEvidenceReference,
            $failurePlan->failureAuditReference,
            $failurePlan->retainPriorCoverage,
            $failurePlan->alertAuthorizedOperations,
            $failurePlan->replacementCoverageRequired,
            $failurePlan->failedAttemptIsNotQualifiedBackup,
            $replacementBackup->backupId,
            $replacementBackup->fingerprint(),
            $evidence->coverageGapEvidenceReference,
            $evidence->replacementCoverageEvidenceReference,
            $evidence->dependencyChainEvidenceReference,
            $evidence->holdAndLegalReviewEvidenceReference,
            true,
        );
    }
}
