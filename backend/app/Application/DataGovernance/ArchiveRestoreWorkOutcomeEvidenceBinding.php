<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ArchiveRestorePublicationPlan;
use App\Domain\DataGovernance\ArchiveRestoreWorkOutcomeEvidence;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use InvalidArgumentException;

/** Binds a recorded restore outcome to its registered common work and exact source/target selection. */
final class ArchiveRestoreWorkOutcomeEvidenceBinding
{
    public static function assertMatches(
        ControlledGovernanceWork $work,
        ArchiveRestorePublicationPlan $plan,
        ArchiveRestoreWorkOutcomeEvidence $outcome,
    ): void {
        $requiredReferences = [
            'archive:'.$plan->archiveId->value,
            'manifest:'.$plan->sourceManifestFingerprint,
            'publication_evidence:'.$plan->evidenceReference,
            $plan->mandatoryAuditEvidenceReference,
            'source_scope:'.$plan->sourceScope,
            'source_context:'.$plan->sourceContext,
        ];
        if ($work->targetScope === null || $work->targetScope->key() !== $plan->destinationContext) {
            throw new InvalidArgumentException('Archive restore outcome evidence does not match registered work.');
        }

        $expectedSelectionFingerprint = ArchiveRestoreWorkRegistration::selectionFingerprint($plan, $work->targetScope);

        if ($work->kind !== GovernanceWorkKind::RetrievalOrRestore
            || $work->logicalOperationId->value !== $plan->operationId->value
            || $work->sourceScope->key() !== 'archive:'.$plan->archiveId->value
            || $work->targetScope?->key() !== $plan->destinationContext
            || $work->sourceCutoff != $plan->sourceCutoff
            || ! hash_equals($work->selectionFingerprint, $expectedSelectionFingerprint)
            || $outcome->operationId->value !== $plan->operationId->value
            || $outcome->archiveId->value !== $plan->archiveId->value
            || $outcome->sourceArchiveVersion !== $plan->sourceArchiveVersion
            || ! hash_equals($outcome->sourceManifestFingerprint, $plan->sourceManifestFingerprint)
            || $outcome->destinationContext !== $plan->destinationContext
            || $outcome->purpose !== $plan->purpose
            || $outcome->targetIdentity !== $plan->targetIdentity
            || $outcome->targetState !== $plan->targetState
            || $outcome->targetVersion !== $plan->targetVersion
            || $outcome->mandatoryAuditEvidenceReference !== $plan->mandatoryAuditEvidenceReference
            || $outcome->occurredAt < $plan->sourceCutoff
            || array_diff($requiredReferences, $work->versionReferences) !== []) {
            throw new InvalidArgumentException('Archive restore outcome evidence does not match registered work.');
        }
    }
}
