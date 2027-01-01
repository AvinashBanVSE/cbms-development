<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Group 13 13.09.R11-R12: preflight only; never performs backup destruction. */
final class BackupRecoveryRetirementLifecycle
{
    public static function plan(
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $backup,
        BackupRecoveryManifest $replacementBackup,
        BackupRecoveryRetirementEvidence $evidence,
    ): BackupRecoveryRetirementPlan {
        if ($operationId->value === $backup->backupId->value
            || $operationId->value === $replacementBackup->backupId->value
            || $backup->backupId->value === $replacementBackup->backupId->value
            || ! $backup->isQualified()
            || ! $replacementBackup->isQualified()
            || $backup->scopeReference !== $replacementBackup->scopeReference
            || ! $evidence->passesFor($operationId, $backup, $replacementBackup)) {
            throw new InvalidArgumentException('Backup recovery retirement is not eligible for preflight.');
        }

        return new BackupRecoveryRetirementPlan(
            $operationId,
            $backup->backupId,
            $backup->fingerprint(),
            $replacementBackup->backupId,
            $replacementBackup->fingerprint(),
            $evidence->retentionDecisionEvidenceReference,
            $evidence->dependencyChainEvidenceReference,
            $evidence->holdAndLegalReviewEvidenceReference,
            $evidence->retirementAuditEvidenceReference,
            true,
            true,
            false,
        );
    }
}
