<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRecoveryTransferSlicePlanner;
use App\Domain\DataGovernance\BackupRecoveryExecutionBudget;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRecoveryTransferCheckpoint;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryTransferSlicePlannerTest extends TestCase
{
    public function test_slice_plan_binds_qualified_source_resume_checkpoint_and_internal_budget(): void
    {
        [$source, $operationId, $checkpoint] = $this->qualifiedRecovery();
        $budget = new BackupRecoveryExecutionBudget(8192, 4096, 250, 100, true, false, 'evidence:budget-1');

        $plan = BackupRecoveryTransferSlicePlanner::prepare(
            $checkpoint, $source, $operationId, $budget, new DateTimeImmutable('2026-01-04T00:00:00Z'),
        );

        self::assertSame($operationId, $plan->operationId);
        self::assertSame($source->backupId, $plan->backupId);
        self::assertSame($source->fingerprint(), $plan->manifestFingerprint);
        self::assertSame('checkpoint:provider-position-v1', $plan->providerCheckpointReference);
        self::assertSame(4096, $plan->ioBytes);
        self::assertSame(100, $plan->cpuMilliseconds);
        self::assertSame('evidence:checkpoint-record-1', $plan->checkpointEvidenceReference);
        self::assertSame('evidence:budget-1', $plan->budgetEvidenceReference);
        self::assertFalse($plan->isPaused());
    }

    public function test_backpressure_returns_a_paused_plan_but_invalid_resume_source_is_rejected(): void
    {
        [$source, $operationId, $checkpoint] = $this->qualifiedRecovery();
        $budget = new BackupRecoveryExecutionBudget(8192, 4096, 250, 100, true, true, 'evidence:budget-2');
        $paused = BackupRecoveryTransferSlicePlanner::prepare(
            $checkpoint, $source, $operationId, $budget, new DateTimeImmutable('2026-01-04T00:00:00Z'),
        );

        self::assertTrue($paused->isPaused());
        self::assertSame(0, $paused->ioBytes);
        self::assertSame(0, $paused->cpuMilliseconds);

        try {
            BackupRecoveryTransferSlicePlanner::prepare(
                $checkpoint, $this->verifiedManifest(), $operationId,
                new BackupRecoveryExecutionBudget(8192, 4096, 250, 100, true, false, 'evidence:budget-3'),
                new DateTimeImmutable('2026-01-04T00:00:00Z'),
            );
            self::fail('Checkpoint for another source produced a transfer slice plan.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery checkpoint is not eligible for this source.', $exception->getMessage());
        }
    }

    /** @return array{BackupRecoveryManifest, CanonicalIdentifier, BackupRecoveryTransferCheckpoint} */
    private function qualifiedRecovery(): array
    {
        $source = $this->verifiedManifest();
        $operationId = CanonicalIdentifier::generate();
        $checkpoint = new BackupRecoveryTransferCheckpoint(
            CanonicalIdentifier::generate(), $operationId, $source->backupId, $source->fingerprint(),
            'checkpoint:provider-position-v1', 8192,
            new DateTimeImmutable('2026-01-04T00:00:00Z'), 'evidence:checkpoint-record-1',
        );

        return [$source, $operationId, $checkpoint];
    }

    private function verifiedManifest(): BackupRecoveryManifest
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }
}
