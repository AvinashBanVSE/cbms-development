<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryTransferCheckpoint;
use InvalidArgumentException;

/** Advances one recovery checkpoint without accepting source changes or progress regressions. */
final class BackupRecoveryCheckpointProgression
{
    public static function advance(
        BackupRecoveryTransferCheckpoint $current,
        BackupRecoveryTransferCheckpoint $candidate,
    ): BackupRecoveryTransferCheckpoint {
        if ($current->operationId->value !== $candidate->operationId->value
            || $current->backupId->value !== $candidate->backupId->value
            || $current->manifestFingerprint !== $candidate->manifestFingerprint) {
            throw new InvalidArgumentException('Backup recovery checkpoint progression is unavailable.');
        }

        if ($current->checkpointId->value === $candidate->checkpointId->value) {
            if ($current->fingerprint() !== $candidate->fingerprint()) {
                throw new InvalidArgumentException('Backup recovery checkpoint progression is unavailable.');
            }

            return $current;
        }

        if ($candidate->transferredBytes < $current->transferredBytes
            || $candidate->observedAt < $current->observedAt) {
            throw new InvalidArgumentException('Backup recovery checkpoint progression is unavailable.');
        }

        return $candidate;
    }
}
