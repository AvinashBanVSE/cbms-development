<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Group 13 13.09.R13-R19 staged recovery safety boundary. */
final class BackupRestoreSafetyLifecycle
{
    public static function plan(
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $source,
        string $destinationContext,
        int $expectedTargetVersion,
        BackupRestoreSafetyEvidence $evidence,
    ): BackupRestoreSafetyPlan {
        if (! $source->isQualified()
            || ! self::isSafeRequiredText($destinationContext)
            || $expectedTargetVersion < 0
            || ! $evidence->passesFor($operationId, $source, $destinationContext, $expectedTargetVersion)) {
            throw new InvalidArgumentException('Backup restore is not safe to stage.');
        }

        return new BackupRestoreSafetyPlan(
            $operationId,
            $source->backupId,
            $source->fingerprint(),
            $evidence->reconciliationEvidenceReference,
            $source->cutoff,
            $source->scopeReference,
            $destinationContext,
            $expectedTargetVersion,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
        );
    }

    private static function isSafeRequiredText(string $value): bool
    {
        return trim($value) !== '' && preg_match('/\p{Cc}/u', $value) === 0;
    }
}
