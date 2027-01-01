<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRecoveryExerciseWorkRegistration;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRecoveryObjectives;
use App\Domain\DataGovernance\BackupRecoveryOperationalPlanMetadata;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryExerciseWorkRegistrationTest extends TestCase
{
    public function test_approved_isolated_exercise_is_prepared_as_exact_pending_common_work(): void
    {
        $source = $this->verifiedManifest();
        $objectives = new BackupRecoveryObjectives(
            $source->scopeReference, 3600, 28800, 'approval:recovery-objectives-v1', true, true,
        );
        $plan = $this->operationalPlan($source->scopeReference, $objectives->approvalEvidenceReference);
        $scope = new GovernanceWorkScope('scope', 'application');
        $operation = CanonicalIdentifier::generate();

        $work = BackupRecoveryExerciseWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $operation, $source, $objectives, $plan, $scope,
            'authority:recovery-exercise-1',
        );

        self::assertSame(GovernanceWorkKind::BackupOrDisasterRecovery, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame(1, $work->initialVersion());
        self::assertSame($operation, $work->logicalOperationId);
        self::assertSame($scope, $work->sourceScope);
        self::assertNull($work->targetScope);
        self::assertSame($source->cutoff, $work->sourceCutoff);
        self::assertContains('backup:'.$source->backupId->value, $work->versionReferences);
        self::assertContains('manifest:'.$source->fingerprint(), $work->versionReferences);
        self::assertContains('objectives:'.$objectives->approvalEvidenceReference, $work->versionReferences);
        self::assertContains('operational_plan:'.$plan->planId->value, $work->versionReferences);
        self::assertContains('operational_plan_fingerprint:'.$plan->fingerprint(), $work->versionReferences);
    }

    public function test_unqualified_or_scope_and_objective_mismatched_exercise_is_rejected(): void
    {
        $source = $this->verifiedManifest();
        $objectives = new BackupRecoveryObjectives(
            $source->scopeReference, 3600, 28800, 'approval:recovery-objectives-v1', true, true,
        );
        $plan = $this->operationalPlan($source->scopeReference, $objectives->approvalEvidenceReference);
        $operation = CanonicalIdentifier::generate();

        foreach ([
            [$this->unverifiedManifest(), $objectives, $plan, new GovernanceWorkScope('scope', 'application')],
            [$source, $objectives, $plan, new GovernanceWorkScope('scope', 'another')],
            [$source, new BackupRecoveryObjectives($source->scopeReference, 3600, 28800, 'approval:other', true, true), $plan,
                new GovernanceWorkScope('scope', 'application')],
            [$source, $objectives, $this->operationalPlan('scope:other', $objectives->approvalEvidenceReference),
                new GovernanceWorkScope('scope', 'application')],
        ] as [$target, $targetObjectives, $targetPlan, $targetScope]) {
            try {
                BackupRecoveryExerciseWorkRegistration::preparePending(
                    CanonicalIdentifier::generate(), $operation, $target, $targetObjectives, $targetPlan, $targetScope,
                    'authority:recovery-exercise-1',
                );
                self::fail('Unqualified or mismatched recovery exercise work was registered.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery exercise work registration is unavailable.', $exception->getMessage());
            }
        }
    }

    private function verifiedManifest(): BackupRecoveryManifest
    {
        $manifest = $this->unverifiedManifest();

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function unverifiedManifest(): BackupRecoveryManifest
    {
        return new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );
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
