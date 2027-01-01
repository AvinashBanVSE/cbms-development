<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryObjectives;
use App\Domain\DataGovernance\BackupRecoveryOperationalPlanMetadata;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Prepares scoped common work for an approved isolated recovery exercise. */
final class BackupRecoveryExerciseWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $source,
        BackupRecoveryObjectives $objectives,
        BackupRecoveryOperationalPlanMetadata $operationalPlan,
        GovernanceWorkScope $scope,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        if (! $source->isQualified()
            || $workId->value === $operationId->value
            || $operationId->value === $source->backupId->value
            || $scope->key() !== $source->scopeReference
            || ! $objectives->passesFor($source->scopeReference)
            || ! $operationalPlan->appliesTo($source->scopeReference, $objectives->approvalEvidenceReference)) {
            throw new InvalidArgumentException('Backup recovery exercise work registration is unavailable.');
        }

        return new ControlledGovernanceWork(
            $workId,
            $operationId,
            GovernanceWorkKind::BackupOrDisasterRecovery,
            $scope,
            null,
            self::selectionFingerprint(
                $operationId,
                $source->backupId,
                $source->fingerprint(),
                $source->cutoff,
                $scope,
                $objectives->approvalEvidenceReference,
                $objectives->approvedRpoSeconds,
                $objectives->approvedRtoSeconds,
                $operationalPlan->planId,
                $operationalPlan->fingerprint(),
            ),
            $authorityEvidenceReference,
            [
                'backup:'.$source->backupId->value,
                'manifest:'.$source->fingerprint(),
                'objectives:'.$objectives->approvalEvidenceReference,
                'operational_plan:'.$operationalPlan->planId->value,
                'operational_plan_fingerprint:'.$operationalPlan->fingerprint(),
            ],
            $source->cutoff,
            null,
            null,
        );
    }

    public static function selectionFingerprint(
        CanonicalIdentifier $operationId,
        CanonicalIdentifier $backupId,
        string $manifestFingerprint,
        \DateTimeImmutable $sourceCutoff,
        GovernanceWorkScope $scope,
        string $objectivesEvidenceReference,
        int $approvedRpoSeconds,
        int $approvedRtoSeconds,
        CanonicalIdentifier $operationalPlanId,
        string $operationalPlanFingerprint,
    ): string {
        return hash('sha256', json_encode([
            $operationId->value,
            $backupId->value,
            $manifestFingerprint,
            $sourceCutoff->format('Y-m-d\\TH:i:s.uP'),
            $scope->key(),
            $objectivesEvidenceReference,
            $approvedRpoSeconds,
            $approvedRtoSeconds,
            $operationalPlanId->value,
            $operationalPlanFingerprint,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
