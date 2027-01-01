<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRecoverySliceLimiter;
use App\Domain\DataGovernance\BackupRecoveryExecutionBudget;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoverySliceLimiterTest extends TestCase
{
    public function test_slice_is_limited_by_supplied_internal_policy_and_current_capacity(): void
    {
        $allowance = BackupRecoverySliceLimiter::allowance(new BackupRecoveryExecutionBudget(
            8192, 4096, 250, 100, true, false, 'evidence:internal-budget-1',
        ));

        self::assertSame(4096, $allowance->ioBytes);
        self::assertSame(100, $allowance->cpuMilliseconds);
        self::assertSame('evidence:internal-budget-1', $allowance->budgetEvidenceReference);
        self::assertFalse($allowance->isPaused());
    }

    public function test_no_fair_share_backpressure_or_exhausted_resource_pauses_the_slice(): void
    {
        foreach ([
            new BackupRecoveryExecutionBudget(8192, 4096, 250, 100, false, false, 'evidence:budget-1'),
            new BackupRecoveryExecutionBudget(8192, 4096, 250, 100, true, true, 'evidence:budget-2'),
            new BackupRecoveryExecutionBudget(8192, 0, 250, 100, true, false, 'evidence:budget-3'),
            new BackupRecoveryExecutionBudget(8192, 4096, 250, 0, true, false, 'evidence:budget-4'),
        ] as $budget) {
            $allowance = BackupRecoverySliceLimiter::allowance($budget);

            self::assertSame(0, $allowance->ioBytes);
            self::assertSame(0, $allowance->cpuMilliseconds);
            self::assertTrue($allowance->isPaused());
        }
    }

    public function test_negative_budget_or_missing_evidence_is_rejected(): void
    {
        foreach ([
            [-1, 4096, 250, 100, 'evidence:budget-1'],
            [8192, 4096, 250, -1, 'evidence:budget-2'],
            [8192, 4096, 250, 100, ''],
        ] as [$maximumIoBytes, $availableIoBytes, $maximumCpuMilliseconds, $availableCpuMilliseconds, $reference]) {
            try {
                new BackupRecoveryExecutionBudget(
                    $maximumIoBytes, $availableIoBytes, $maximumCpuMilliseconds, $availableCpuMilliseconds,
                    true, false, $reference,
                );
                self::fail('Invalid internal recovery budget was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery execution budget is unavailable.', $exception->getMessage());
            }
        }
    }
}
