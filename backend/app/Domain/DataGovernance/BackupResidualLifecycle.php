<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Group 13 13.10.R20-R21: record a suppressed residual without claiming its destruction. */
final class BackupResidualLifecycle
{
    public static function recordPendingResidual(
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $backup,
        BackupResidualEvidence $evidence,
    ): BackupResidualPlan {
        if ($operationId->value === $backup->backupId->value
            || ! $evidence->passesFor($operationId, $backup)) {
            throw new InvalidArgumentException('Backup residual evidence is not eligible for recording.');
        }

        return new BackupResidualPlan(
            $operationId,
            $backup->backupId,
            $backup->fingerprint(),
            $backup->scopeReference,
            $backup->cutoff,
            $evidence->suppressionMarkerEvidenceReference,
            $evidence->lawfulDeadlineEvidenceReference,
            $evidence->authorizedSanitizationPathEvidenceReference,
            $evidence->residualAuditEvidenceReference,
            BackupResidualOutcome::BACKUP_RESIDUAL_PENDING,
            true,
            true,
            true,
            true,
            false,
            false,
            true,
        );
    }
}
