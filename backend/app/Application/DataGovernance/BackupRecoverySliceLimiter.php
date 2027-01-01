<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryExecutionBudget;
use App\Domain\DataGovernance\BackupRecoverySliceAllowance;

/** Applies caller-provided internal resource limits without inventing quota defaults. */
final class BackupRecoverySliceLimiter
{
    public static function allowance(BackupRecoveryExecutionBudget $budget): BackupRecoverySliceAllowance
    {
        if (! $budget->fairShareGranted || $budget->backpressureActive) {
            return new BackupRecoverySliceAllowance(0, 0, $budget->budgetEvidenceReference);
        }

        $ioBytes = min($budget->maximumIoBytes, $budget->availableIoBytes);
        $cpuMilliseconds = min($budget->maximumCpuMilliseconds, $budget->availableCpuMilliseconds);

        if ($ioBytes === 0 || $cpuMilliseconds === 0) {
            return new BackupRecoverySliceAllowance(0, 0, $budget->budgetEvidenceReference);
        }

        return new BackupRecoverySliceAllowance($ioBytes, $cpuMilliseconds, $budget->budgetEvidenceReference);
    }
}
