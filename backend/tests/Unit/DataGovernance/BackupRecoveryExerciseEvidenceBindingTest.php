<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRecoveryExerciseEvidenceBinding;
use App\Application\DataGovernance\BackupRecoveryExerciseWorkRegistration;
use App\Domain\DataGovernance\BackupRecoveryExercise;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRecoveryObjectives;
use App\Domain\DataGovernance\BackupRecoveryOperationalPlanMetadata;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryExerciseEvidenceBindingTest extends TestCase
{
    public function test_exercise_evidence_binds_to_exact_registered_recovery_work(): void
    {
        [$work, $source, $objectives, $plan] = $this->registeredWork();
        $exercise = $this->exercise($work->logicalOperationId, $source, $objectives, $plan);

        BackupRecoveryExerciseEvidenceBinding::assertMatches($work, $exercise);

        self::assertTrue($exercise->isReadinessEvidence());
    }

    public function test_unrelated_scope_operation_plan_or_backup_evidence_is_rejected(): void
    {
        [$work, $source, $objectives, $plan] = $this->registeredWork();
        $otherSource = $this->verifiedManifest('scope:other');
        $otherObjectives = new BackupRecoveryObjectives($otherSource->scopeReference, 3600, 28800, 'approval:objectives-v1', true, true);
        $otherPlan = $this->operationalPlan($otherSource->scopeReference, $otherObjectives->approvalEvidenceReference);
        $otherBackup = $this->verifiedManifest($source->scopeReference);
        $cases = [
            $this->exercise(CanonicalIdentifier::generate(), $source, $objectives, $plan),
            $this->exercise($work->logicalOperationId, $otherSource, $otherObjectives, $otherPlan),
            $this->exercise($work->logicalOperationId, $otherBackup, $objectives, $plan),
            $this->exercise(
                $work->logicalOperationId, $source, $objectives,
                $this->operationalPlan($source->scopeReference, $objectives->approvalEvidenceReference),
            ),
        ];

        foreach ($cases as $exercise) {
            try {
                BackupRecoveryExerciseEvidenceBinding::assertMatches($work, $exercise);
                self::fail('Recovery exercise evidence unrelated to registered work was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame(
                    'Backup recovery exercise evidence does not match registered work.',
                    $exception->getMessage(),
                );
            }
        }
    }

    /** @return array{ControlledGovernanceWork, BackupRecoveryManifest, BackupRecoveryObjectives, BackupRecoveryOperationalPlanMetadata} */
    private function registeredWork(): array
    {
        $source = $this->verifiedManifest('scope:application');
        $objectives = new BackupRecoveryObjectives($source->scopeReference, 3600, 28800, 'approval:objectives-v1', true, true);
        $plan = $this->operationalPlan($source->scopeReference, $objectives->approvalEvidenceReference);
        $work = BackupRecoveryExerciseWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $source, $objectives, $plan,
            new GovernanceWorkScope('scope', 'application'), 'authority:recovery-exercise',
        );

        return [$work, $source, $objectives, $plan];
    }

    private function exercise(
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $source,
        BackupRecoveryObjectives $objectives,
        BackupRecoveryOperationalPlanMetadata $plan,
        ?DateTimeImmutable $performedAt = null,
    ): BackupRecoveryExercise {
        return BackupRecoveryExercise::record(
            CanonicalIdentifier::generate(), $operationId, $source, $objectives, $plan,
            $performedAt ?? new DateTimeImmutable('2026-01-04T00:00:00Z'),
            1800, 14400, true, true, true, true, true, true,
        );
    }

    private function verifiedManifest(string $scope): BackupRecoveryManifest
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), $scope, new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function operationalPlan(string $scope, string $objectives): BackupRecoveryOperationalPlanMetadata
    {
        return new BackupRecoveryOperationalPlanMetadata(
            CanonicalIdentifier::generate(), $scope, $objectives,
            'role:recovery-owner', 'incident:recovery-process', 'escalation:operations',
            'priority:foundation-criticality', ['dependency:database'], ['sequence:restore'],
            'runbook:recovery-v1', ['test:restore-exercise'],
        );
    }
}
