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
}
