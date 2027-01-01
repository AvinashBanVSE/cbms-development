<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRestoreSafetyPlan;
use App\Domain\DataGovernance\BackupRestoreWorkOutcomeEvidence;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use InvalidArgumentException;

/** Binds a staged restore result to its exact registered work and protected selection. */
final class BackupRestoreWorkOutcomeEvidenceBinding
{
    public static function assertMatches(
        ControlledGovernanceWork $work,
        BackupRestoreSafetyPlan $plan,
        BackupRestoreWorkOutcomeEvidence $outcome,
    ): void {
        $requiredReferences = [
            'backup:'.$plan->backupId->value,
            'manifest:'.$plan->manifestFingerprint,
            $plan->reconciliationEvidenceReference,
            'target_version:'.$plan->expectedTargetVersion,
        ];

        if ($work->targetScope === null
            || $work->targetScope->key() !== $plan->destinationContext
            || $work->sourceScope->key() !== $plan->sourceScopeReference) {
            throw new InvalidArgumentException('Backup restore work outcome evidence does not match registered work.');
        }

        $expectedSelectionFingerprint = BackupRestoreWorkRegistration::selectionFingerprint(
            $plan,
            $work->sourceScope,
            $work->targetScope,
        );

        if ($work->kind !== GovernanceWorkKind::BackupOrDisasterRecovery
            || $work->logicalOperationId->value !== $plan->operationId->value
            || $work->sourceCutoff != $plan->sourceCutoff
            || ! hash_equals($work->selectionFingerprint, $expectedSelectionFingerprint)
            || $outcome->operationId->value !== $plan->operationId->value
            || $outcome->backupId->value !== $plan->backupId->value
            || ! hash_equals($outcome->manifestFingerprint, $plan->manifestFingerprint)
            || $outcome->reconciliationEvidenceReference !== $plan->reconciliationEvidenceReference
            || $outcome->sourceCutoff != $plan->sourceCutoff
            || $outcome->destinationContext !== $plan->destinationContext
            || $outcome->expectedTargetVersion !== $plan->expectedTargetVersion
            || $outcome->occurredAt < $plan->sourceCutoff
            || $outcome->integrityVerified !== true
            || $outcome->externalEffectsInhibited !== true
            || $outcome->replaySuppressionApplied !== true
            || array_diff($requiredReferences, $work->versionReferences) !== []) {
            throw new InvalidArgumentException('Backup restore work outcome evidence does not match registered work.');
        }
    }
}
