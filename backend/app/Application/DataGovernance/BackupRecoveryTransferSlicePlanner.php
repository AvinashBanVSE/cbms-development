<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryExecutionBudget;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryTransferCheckpoint;
use App\Domain\DataGovernance\BackupRecoveryTransferSlicePlan;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Combines exact resume eligibility with the caller-provided bounded slice allowance. */
final class BackupRecoveryTransferSlicePlanner
{
    public static function prepare(
        BackupRecoveryTransferCheckpoint $checkpoint,
        BackupRecoveryManifest $source,
        CanonicalIdentifier $operationId,
        BackupRecoveryExecutionBudget $budget,
        DateTimeImmutable $evaluatedAt,
    ): BackupRecoveryTransferSlicePlan {
        $checkpointReference = BackupRecoveryResumeEligibility::checkpointReference(
            $checkpoint,
            $source,
            $operationId,
            $evaluatedAt,
        );
        $allowance = BackupRecoverySliceLimiter::allowance($budget);

        return new BackupRecoveryTransferSlicePlan(
            $operationId,
            $source->backupId,
            $source->fingerprint(),
            $checkpointReference,
            $allowance->ioBytes,
            $allowance->cpuMilliseconds,
            $checkpoint->evidenceReference,
            $allowance->budgetEvidenceReference,
        );
    }
}
