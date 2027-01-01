<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryTransferCheckpoint;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Returns only the protected checkpoint reference after exact source binding succeeds. */
final class BackupRecoveryResumeEligibility
{
    public static function checkpointReference(
        BackupRecoveryTransferCheckpoint $checkpoint,
        BackupRecoveryManifest $source,
        CanonicalIdentifier $operationId,
        DateTimeImmutable $evaluatedAt,
    ): string {
        if (! $source->isQualified()
            || $source->verification === null
            || ($source->expiresAt !== null && $evaluatedAt >= $source->expiresAt)
            || $checkpoint->backupId->value !== $source->backupId->value
            || $checkpoint->manifestFingerprint !== $source->fingerprint()
            || $checkpoint->operationId->value !== $operationId->value
            || $checkpoint->observedAt > $evaluatedAt
            || $checkpoint->observedAt < $source->verification->verifiedAt) {
            throw new InvalidArgumentException('Backup recovery checkpoint is not eligible for this source.');
        }

        return $checkpoint->providerCheckpointReference;
    }
}
