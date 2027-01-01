<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryOutcomeEvidence;
use App\Domain\DataGovernance\BackupRecoveryExercise;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use InvalidArgumentException;

/** Binds a recorded recovery result to its exact registered backup work and source. */
final class BackupRecoveryOutcomeEvidenceBinding
{
    public static function assertMatches(
        ControlledGovernanceWork $work,
        BackupRecoveryExercise $exercise,
        BackupRecoveryOutcomeEvidence $outcome,
    ): void {
        BackupRecoveryExerciseEvidenceBinding::assertMatches($work, $exercise);

        $requiredReferences = [
            'backup:'.$outcome->backupId->value,
            'manifest:'.$outcome->manifestFingerprint,
        ];

        if ($work->kind !== GovernanceWorkKind::BackupOrDisasterRecovery
            || $work->logicalOperationId->value !== $outcome->operationId->value
            || $exercise->operationId->value !== $outcome->operationId->value
            || $exercise->backupId->value !== $outcome->backupId->value
            || ! hash_equals($exercise->manifestFingerprint, $outcome->manifestFingerprint)
            || $work->targetScope !== null
            || $outcome->actualRecoveryCutoff < $work->sourceCutoff
            || array_diff($requiredReferences, $work->versionReferences) !== []) {
            throw new InvalidArgumentException('Backup recovery outcome evidence does not match registered work.');
        }
    }
}
