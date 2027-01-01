<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRecoveryCheckpointProgression;
use App\Domain\DataGovernance\BackupRecoveryTransferCheckpoint;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryCheckpointProgressionTest extends TestCase
{
    public function test_checkpoint_progress_is_monotonic_for_the_same_recovery_source(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = CanonicalIdentifier::generate();
        $manifest = hash('sha256', 'manifest-v1');
        $current = $this->checkpoint($operation, $backup, $manifest, 8192, '2026-01-04T00:00:00Z');
        $next = $this->checkpoint($operation, $backup, $manifest, 16384, '2026-01-04T00:01:00Z');

        self::assertSame(
            $next,
            BackupRecoveryCheckpointProgression::advance($current, $next),
        );
    }

    public function test_exact_checkpoint_replay_is_idempotent_and_changed_replay_is_rejected(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = CanonicalIdentifier::generate();
        $manifest = hash('sha256', 'manifest-v1');
        $current = $this->checkpoint($operation, $backup, $manifest, 8192, '2026-01-04T00:00:00Z');
        $same = $this->checkpoint(
            $operation, $backup, $manifest, 8192, '2026-01-04T00:00:00Z', $current->checkpointId,
        );

        self::assertSame($current, BackupRecoveryCheckpointProgression::advance($current, $same));

        $changedReplay = $this->checkpoint(
            $operation, $backup, $manifest, 16384, '2026-01-04T00:01:00Z', $current->checkpointId,
        );
        $this->assertRejected($current, $changedReplay);
    }

    public function test_source_byte_or_time_regression_is_rejected(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = CanonicalIdentifier::generate();
        $manifest = hash('sha256', 'manifest-v1');
        $current = $this->checkpoint($operation, $backup, $manifest, 8192, '2026-01-04T00:01:00Z');

        $this->assertRejected(
            $current,
            $this->checkpoint(CanonicalIdentifier::generate(), $backup, $manifest, 16384, '2026-01-04T00:02:00Z'),
        );
        $this->assertRejected(
            $current,
            $this->checkpoint($operation, CanonicalIdentifier::generate(), $manifest, 16384, '2026-01-04T00:02:00Z'),
        );
        $this->assertRejected(
            $current,
            $this->checkpoint($operation, $backup, hash('sha256', 'manifest-v2'), 16384, '2026-01-04T00:02:00Z'),
        );
        $this->assertRejected(
            $current,
            $this->checkpoint($operation, $backup, $manifest, 4096, '2026-01-04T00:02:00Z'),
        );
        $this->assertRejected(
            $current,
            $this->checkpoint($operation, $backup, $manifest, 8192, '2026-01-04T00:00:00Z'),
        );
    }

    private function assertRejected(
        BackupRecoveryTransferCheckpoint $current,
        BackupRecoveryTransferCheckpoint $candidate,
    ): void {
        try {
            BackupRecoveryCheckpointProgression::advance($current, $candidate);
            self::fail('Invalid recovery checkpoint progression was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery checkpoint progression is unavailable.', $exception->getMessage());
        }
    }

    private function checkpoint(
        CanonicalIdentifier $operation,
        CanonicalIdentifier $backup,
        string $manifest,
        int $bytes,
        string $observedAt,
        ?CanonicalIdentifier $checkpointId = null,
    ): BackupRecoveryTransferCheckpoint {
        return new BackupRecoveryTransferCheckpoint(
            $checkpointId ?? CanonicalIdentifier::generate(), $operation, $backup, $manifest,
            'checkpoint:provider-position-v1', $bytes,
            new DateTimeImmutable($observedAt), 'evidence:checkpoint-record-1',
        );
    }
}
