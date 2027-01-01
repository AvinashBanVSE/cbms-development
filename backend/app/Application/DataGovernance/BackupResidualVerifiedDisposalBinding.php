<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupResidualPlan;
use App\Domain\DataGovernance\BackupResidualVerifiedDisposalEvidence;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\DisposalOutcome;
use App\Domain\DataGovernance\GovernanceWorkKind;
use InvalidArgumentException;

/** Allows completion only for exact, fully verified residual disposal with no unresolved copies. */
final class BackupResidualVerifiedDisposalBinding
{
    /** Materializes a factual completed record only after exact evidence validation. */
    public static function complete(
        ControlledGovernanceWork $work,
        BackupResidualPlan $pending,
        BackupResidualVerifiedDisposalEvidence $evidence,
    ): BackupResidualPlan {
        self::assertCompletes($work, $pending, $evidence);

        return new BackupResidualPlan(
            $pending->operationId,
            $pending->backupId,
            $pending->backupManifestFingerprint,
            $pending->backupScopeReference,
            $pending->backupCutoff,
            $pending->suppressionMarkerEvidenceReference,
            $pending->lawfulDeadlineEvidenceReference,
            $pending->authorizedSanitizationPathEvidenceReference,
            $pending->residualAuditEvidenceReference,
            DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE,
            true,
            true,
            false,
            false,
            true,
            true,
            true,
            $evidence->copyOutcomeEvidenceReference,
            $evidence->copyOutcomeFingerprint,
            $evidence->verifiedAt,
        );
    }

    public static function assertCompletes(
        ControlledGovernanceWork $work,
        BackupResidualPlan $pending,
        BackupResidualVerifiedDisposalEvidence $evidence,
    ): void {
        $requiredReferences = [
            'backup:'.$pending->backupId->value,
            'manifest:'.$pending->backupManifestFingerprint,
            'suppression_marker:'.$pending->suppressionMarkerEvidenceReference,
            'lawful_deadline:'.$pending->lawfulDeadlineEvidenceReference,
            'sanitization_path:'.$pending->authorizedSanitizationPathEvidenceReference,
            'residual_audit:'.$pending->residualAuditEvidenceReference,
        ];

        if ($work->kind !== GovernanceWorkKind::PermanentDisposal
            || $work->logicalOperationId->value !== $pending->operationId->value
            || $work->sourceScope->key() !== $pending->backupScopeReference
            || $work->targetScope !== null
            || $work->sourceCutoff != $pending->backupCutoff
            || ! hash_equals($work->selectionFingerprint, BackupResidualWorkRegistration::selectionFingerprint($pending))
            || $pending->outcome !== DisposalOutcome::BACKUP_RESIDUAL_PENDING
            || $evidence->operationId->value !== $pending->operationId->value
            || $evidence->backupId->value !== $pending->backupId->value
            || ! hash_equals($evidence->backupManifestFingerprint, $pending->backupManifestFingerprint)
            || $evidence->scopeReference !== $pending->backupScopeReference
            || $evidence->backupCutoff != $pending->backupCutoff
            || $evidence->suppressionMarkerEvidenceReference !== $pending->suppressionMarkerEvidenceReference
            || $evidence->lawfulDeadlineEvidenceReference !== $pending->lawfulDeadlineEvidenceReference
            || $evidence->authorizedSanitizationPathEvidenceReference !== $pending->authorizedSanitizationPathEvidenceReference
            || $evidence->residualAuditEvidenceReference !== $pending->residualAuditEvidenceReference
            || $evidence->verifiedAt < $pending->backupCutoff
            || $evidence->normalAccessSuppressed !== true
            || $evidence->backupReusePrevented !== true
            || $evidence->destructionPerformed !== true
            || $evidence->allRequiredCopiesVerified !== true
            || $evidence->withinDefinedScope !== true
            || $evidence->requiredCopyCount < 1
            || $evidence->requiredCopyCount !== $evidence->verifiedCopyCount
            || $evidence->unresolvedCopyCount !== 0
            || $pending->backupResidualPending !== true
            || $pending->awaitingExternalVerification !== true
            || $pending->normalAccessSuppressed !== true
            || $pending->backupReusePrevented !== true
            || $pending->destructionPerformed !== false
            || $pending->verifiedDisposedWithinDefinedScope !== false
            || $pending->commonDisposalGovernanceRequired !== true
            || ! self::containsRequiredReferences($requiredReferences, $work->versionReferences)) {
            throw new InvalidArgumentException('Backup residual disposal evidence does not complete registered work.');
        }
    }

    /**
     * @param  list<string>  $requiredReferences
     * @param  list<mixed>  $registeredReferences
     */
    private static function containsRequiredReferences(array $requiredReferences, array $registeredReferences): bool
    {
        foreach ($requiredReferences as $reference) {
            if (! in_array($reference, $registeredReferences, true)) {
                return false;
            }
        }

        return true;
    }
}
