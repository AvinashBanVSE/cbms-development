<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ArchiveProviderMigrationOutcomeEvidence;
use App\Domain\DataGovernance\ArchiveProviderMigrationPlan;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use InvalidArgumentException;

/** Binds verified copy and cutover evidence to the exact registered migration selection. */
final class ArchiveProviderMigrationOutcomeEvidenceBinding
{
    public static function assertMatches(
        ControlledGovernanceWork $work,
        ArchiveProviderMigrationPlan $plan,
        ArchiveProviderMigrationOutcomeEvidence $outcome,
    ): void {
        $requiredReferences = [
            'archive:'.$plan->archiveId->value,
            'manifest:'.$plan->sourceManifestFingerprint,
            'source_object:'.$plan->currentObjectReference->key(),
            'source_object_version:'.$plan->expectedObjectVersion,
            'destination_object:'.$plan->destinationObjectReference->key(),
            'archive_version:'.$plan->expectedArchiveVersion,
        ];
        $expectedSelectionFingerprint = ArchiveProviderMigrationWorkRegistration::selectionFingerprint($plan);

        if ($work->kind !== GovernanceWorkKind::ArchiveProviderMigration
            || $work->logicalOperationId->value !== $plan->operationId->value
            || $work->sourceScope->key() !== $plan->currentObjectReference->scope.':'.$plan->currentObjectReference->stableId
            || $work->targetScope?->key() !== $plan->destinationObjectReference->scope.':'.$plan->destinationObjectReference->stableId
            || $work->sourceCutoff != $plan->sourceCutoff
            || ! hash_equals($work->selectionFingerprint, $expectedSelectionFingerprint)
            || $outcome->operationId->value !== $plan->operationId->value
            || $outcome->archiveId->value !== $plan->archiveId->value
            || ! hash_equals($outcome->sourceManifestFingerprint, $plan->sourceManifestFingerprint)
            || $outcome->archiveVersion !== $plan->expectedArchiveVersion
            || $outcome->sourceObjectVersion !== $plan->expectedObjectVersion
            || $outcome->sourceObjectReference->key() !== $plan->currentObjectReference->key()
            || $outcome->destinationObjectReference->key() !== $plan->destinationObjectReference->key()
            || ! $outcome->sourceCopyRetainedThroughCutover
            || $outcome->occurredAt < $plan->sourceCutoff
            || array_diff($requiredReferences, $work->versionReferences) !== []) {
            throw new InvalidArgumentException('Archive provider migration outcome evidence does not match registered work.');
        }
    }
}
