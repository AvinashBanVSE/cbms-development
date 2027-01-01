<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryFailurePlan;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Prepares common pending recovery work after a definitive backup failure. */
final class BackupRecoveryFailureWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        BackupRecoveryFailurePlan $plan,
        GovernanceWorkScope $scope,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        if ($scope->key() !== $plan->priorScopeReference
            || ! $plan->retainPriorCoverage
            || ! $plan->alertAuthorizedOperations
            || ! $plan->replacementCoverageRequired
            || ! $plan->failedAttemptIsNotQualifiedBackup
            || $plan->replacementCoverageVerified
            || $plan->replacementBackupId !== null) {
            throw new InvalidArgumentException('Backup recovery failure work registration is unavailable.');
        }

        $selectionFingerprint = hash('sha256', json_encode([
            $plan->failedAttemptOperationId->value,
            $plan->priorBackupId->value,
            $plan->priorManifestFingerprint,
            $plan->priorScopeReference,
            $plan->priorBackupCutoff->format('Y-m-d\\TH:i:s.uP'),
            $plan->failureOutcomeEvidenceReference,
            $plan->coverageGapEvidenceReference,
            $plan->operationsAlertEvidenceReference,
            $plan->failureAuditReference,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return new ControlledGovernanceWork(
            $workId,
            $plan->failedAttemptOperationId,
            GovernanceWorkKind::BackupOrDisasterRecovery,
            $scope,
            null,
            $selectionFingerprint,
            $authorityEvidenceReference,
            [
                'failed_attempt:'.$plan->failedAttemptOperationId->value,
                'prior_backup:'.$plan->priorBackupId->value,
                'prior_manifest:'.$plan->priorManifestFingerprint,
                'failure_outcome:'.$plan->failureOutcomeEvidenceReference,
                'coverage_gap:'.$plan->coverageGapEvidenceReference,
                'operations_alert:'.$plan->operationsAlertEvidenceReference,
                'failure_audit:'.$plan->failureAuditReference,
            ],
            $plan->priorBackupCutoff,
            null,
            null,
        );
    }
}
