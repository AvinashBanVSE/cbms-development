<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use InvalidArgumentException;

/** Binds observed removal completion to the exact registered work and archive selection. */
final class OperationalCopyRemovalOutcomeEvidenceBinding
{
    public static function assertMatches(
        ControlledGovernanceWork $work,
        OperationalCopyRemovalPlan $plan,
        OperationalCopyRemovalOutcomeEvidence $outcome,
    ): void {
        $requiredReferences = [
            'archive:'.$plan->verifiedArchiveId->value,
            'archive_manifest:'.$plan->verifiedArchiveFingerprint,
            'record_purpose:'.$plan->recordPurposeCode,
            'disposal_evidence:'.$plan->disposalEvidenceFingerprint,
            $plan->mandatoryAuditEvidenceReference,
            'logical_record:'.$plan->targetLogicalReference->key(),
            'storage_object:'.$plan->targetReference->key(),
            'storage_object_version:'.$plan->expectedTargetVersion,
            'object_kind:'.$plan->targetKind->value,
            ...$plan->revalidationEvidenceReferences,
        ];
        if ($plan->retentionPolicyCode !== null) {
            $requiredReferences[] = 'retention_policy:'.$plan->retentionPolicyCode;
        }
        if ($plan->offboardingWindowFingerprint !== null) {
            $requiredReferences[] = 'offboarding_window:'.$plan->offboardingWindowFingerprint;
        }

        if ($work->targetScope === null) {
            throw new InvalidArgumentException('Operational copy removal outcome does not match registered work.');
        }
        $expectedSelectionFingerprint = OperationalCopyRemovalWorkRegistration::selectionFingerprint(
            $plan,
            $work->sourceScope,
            $work->targetScope,
        );

        if ($work->kind !== GovernanceWorkKind::OperationalCopyRemoval
            || $work->logicalOperationId->value !== $plan->operationId->value
            || $work->sourceScope->key() !== $plan->targetLogicalReference->key()
            || $work->targetScope?->key() !== $plan->targetReference->key()
            || $work->sourceCutoff != $plan->sourceCutoff
            || ! hash_equals($work->selectionFingerprint, $expectedSelectionFingerprint)
            || $outcome->operationId->value !== $plan->operationId->value
            || $outcome->targetReference->key() !== $plan->targetReference->key()
            || $outcome->targetLogicalReference->key() !== $plan->targetLogicalReference->key()
            || $outcome->targetKind !== $plan->targetKind
            || $outcome->expectedTargetVersion !== $plan->expectedTargetVersion
            || $outcome->verifiedArchiveId->value !== $plan->verifiedArchiveId->value
            || ! hash_equals($outcome->verifiedArchiveFingerprint, $plan->verifiedArchiveFingerprint)
            || $outcome->recordPurposeCode !== $plan->recordPurposeCode
            || $outcome->retentionPolicyCode !== $plan->retentionPolicyCode
            || ! hash_equals($outcome->disposalEvidenceFingerprint, $plan->disposalEvidenceFingerprint)
            || ! hash_equals($outcome->mandatoryAuditEvidenceReference, $plan->mandatoryAuditEvidenceReference)
            || $outcome->revalidatedEvidenceReferences !== $plan->revalidationEvidenceReferences
            || $outcome->revalidatedTargetVersion !== $plan->expectedTargetVersion
            || $outcome->currentAuthorityVerified !== true
            || $outcome->targetVersionCurrent !== true
            || $outcome->retentionAndLawfulPurposeVerified !== true
            || $outcome->preservationCoverageClear !== true
            || $outcome->dependenciesClear !== true
            || $outcome->archiveStillVerified !== true
            || ($plan->closureRelated
                ? $outcome->offboardingWindowStillCompleted !== true
                : $outcome->offboardingWindowStillCompleted !== null)
            || $outcome->removalConfirmed !== true
            || $outcome->occurredAt < $plan->sourceCutoff
            || array_filter(
                $requiredReferences,
                static fn (string $reference): bool => ! in_array($reference, $work->versionReferences, true),
            ) !== []) {
            throw new InvalidArgumentException('Operational copy removal outcome does not match registered work.');
        }
    }
}
