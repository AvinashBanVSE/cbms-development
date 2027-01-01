<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupResidualOutcome;
use App\Domain\DataGovernance\BackupResidualPlan;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Prepares exact pending common disposal work for a suppressed backup residual. */
final class BackupResidualWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        BackupResidualPlan $plan,
        GovernanceWorkScope $scope,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        if ($scope->key() !== $plan->backupScopeReference
            || $plan->outcome !== BackupResidualOutcome::BACKUP_RESIDUAL_PENDING
            || ! $plan->backupResidualPending
            || ! $plan->normalAccessSuppressed
            || ! $plan->backupReusePrevented
            || ! $plan->awaitingExternalVerification
            || $plan->destructionPerformed
            || $plan->verifiedDisposedWithinDefinedScope
            || ! $plan->commonDisposalGovernanceRequired) {
            throw new InvalidArgumentException('Backup residual work registration is unavailable.');
        }

        return new ControlledGovernanceWork(
            $workId,
            $plan->operationId,
            GovernanceWorkKind::PermanentDisposal,
            $scope,
            null,
            self::selectionFingerprint($plan),
            $authorityEvidenceReference,
            [
                'backup:'.$plan->backupId->value,
                'manifest:'.$plan->backupManifestFingerprint,
                'suppression_marker:'.$plan->suppressionMarkerEvidenceReference,
                'lawful_deadline:'.$plan->lawfulDeadlineEvidenceReference,
                'sanitization_path:'.$plan->authorizedSanitizationPathEvidenceReference,
                'residual_audit:'.$plan->residualAuditEvidenceReference,
            ],
            $plan->backupCutoff,
            null,
            null,
        );
    }

    public static function selectionFingerprint(BackupResidualPlan $plan): string
    {
        return hash('sha256', json_encode([
            $plan->operationId->value,
            $plan->backupId->value,
            $plan->backupManifestFingerprint,
            $plan->backupScopeReference,
            $plan->backupCutoff->format('Y-m-d\\TH:i:s.uP'),
            $plan->suppressionMarkerEvidenceReference,
            $plan->lawfulDeadlineEvidenceReference,
            $plan->authorizedSanitizationPathEvidenceReference,
            $plan->residualAuditEvidenceReference,
            $plan->outcome->value,
            $plan->verifiedDisposalEvidenceReference,
            $plan->verifiedDisposalOutcomeFingerprint,
            $plan->verifiedDisposedAt?->format('Y-m-d\\TH:i:s.uP'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
