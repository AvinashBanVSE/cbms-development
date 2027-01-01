<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryExercise;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use InvalidArgumentException;

/** Verifies that recorded exercise evidence belongs to its registered common work. */
final class BackupRecoveryExerciseEvidenceBinding
{
    public static function assertMatches(
        ControlledGovernanceWork $work,
        BackupRecoveryExercise $exercise,
    ): void {
        $requiredReferences = [
            'backup:'.$exercise->backupId->value,
            'manifest:'.$exercise->manifestFingerprint,
            'objectives:'.$exercise->objectivesEvidenceReference,
            'operational_plan:'.$exercise->operationalPlanId->value,
            'operational_plan_fingerprint:'.$exercise->operationalPlanFingerprint,
        ];
        $expectedSelectionFingerprint = BackupRecoveryExerciseWorkRegistration::selectionFingerprint(
            $exercise->operationId,
            $exercise->backupId,
            $exercise->manifestFingerprint,
            $work->sourceCutoff,
            $work->sourceScope,
            $exercise->objectivesEvidenceReference,
            $exercise->approvedRpoSeconds,
            $exercise->approvedRtoSeconds,
            $exercise->operationalPlanId,
            $exercise->operationalPlanFingerprint,
        );

        if ($work->kind !== GovernanceWorkKind::BackupOrDisasterRecovery
            || $work->logicalOperationId->value !== $exercise->operationId->value
            || $work->sourceScope->key() !== $exercise->scopeReference
            || $work->targetScope !== null
            || ! hash_equals($work->selectionFingerprint, $expectedSelectionFingerprint)
            || $exercise->performedAt < $work->sourceCutoff
            || array_diff($requiredReferences, $work->versionReferences) !== []) {
            throw new InvalidArgumentException('Backup recovery exercise evidence does not match registered work.');
        }
    }
}
