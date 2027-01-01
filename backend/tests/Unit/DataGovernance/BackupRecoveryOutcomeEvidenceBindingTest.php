<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRecoveryExerciseWorkRegistration;
use App\Application\DataGovernance\BackupRecoveryOutcomeEvidenceBinding;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRecoveryExercise;
use App\Domain\DataGovernance\BackupRecoveryObjectives;
use App\Domain\DataGovernance\BackupRecoveryOperationalPlanMetadata;
use App\Domain\DataGovernance\BackupRecoveryOutcomeEvidence;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryOutcomeEvidenceBindingTest extends TestCase
{
    public function test_recovery_outcome_binds_to_exact_registered_backup_work(): void
    {
        [$source, $work] = $this->registeredWork();
        $exercise = $this->exercise($source, $work->logicalOperationId);

        BackupRecoveryOutcomeEvidenceBinding::assertMatches($work, $exercise, $this->outcome($source, $work->logicalOperationId));
        self::assertContains('backup:'.$source->backupId->value, $work->versionReferences);
    }

    public function test_outcome_for_other_operation_or_recovery_source_is_rejected(): void
    {
        [$source, $work] = $this->registeredWork();
        $otherSource = $this->verifiedManifest();
        $exercise = $this->exercise($source, $work->logicalOperationId);

        foreach ([
            $this->outcome($source, CanonicalIdentifier::generate()),
            $this->outcome($otherSource, $work->logicalOperationId),
        ] as $outcome) {
            try {
                BackupRecoveryOutcomeEvidenceBinding::assertMatches($work, $exercise, $outcome);
                self::fail('Outcome for another operation or backup source was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery outcome evidence does not match registered work.', $exception->getMessage());
            }
        }
    }

    public function test_recovery_cutoff_before_registered_source_cutoff_is_rejected(): void
    {
        [$source, $work] = $this->registeredWork();
        $exercise = $this->exercise($source, $work->logicalOperationId);
        $outcome = BackupRecoveryOutcomeEvidence::record(
            CanonicalIdentifier::generate(), $work->logicalOperationId, $source,
            new DateTimeImmutable('2025-12-31T23:59:59Z'), null, null, null,
            'evidence:verification-1', 'evidence:replay-suppression-1', 'evidence:reconciliation-1', null, null,
        );

        try {
            BackupRecoveryOutcomeEvidenceBinding::assertMatches($work, $exercise, $outcome);
            self::fail('Recovery outcome predating the registered source cutoff was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery outcome evidence does not match registered work.', $exception->getMessage());
        }
    }

    /** @return array{BackupRecoveryManifest, ControlledGovernanceWork} */
    private function registeredWork(): array
    {
        $source = $this->verifiedManifest();
        $scope = new GovernanceWorkScope('scope', 'application');
        $operation = CanonicalIdentifier::generate();
        $work = BackupRecoveryExerciseWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $operation, $source,
            new BackupRecoveryObjectives('scope:application', 3600, 7200, 'approval:rpo-rto-1', true, true),
            new BackupRecoveryOperationalPlanMetadata(
                CanonicalIdentifier::generate(), 'scope:application', 'approval:rpo-rto-1',
                'role:recovery-owner', 'incident:recovery-process', 'escalation:operations',
                'priority:foundation-criticality', ['dependency:database'], ['sequence:restore'],
                'runbook:recovery-v1', ['test:restore-exercise'],
            ),
            $scope,
            'recovery_authority:proof-1',
        );

        return [$source, $work];
    }

    private function verifiedManifest(): BackupRecoveryManifest
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function outcome(BackupRecoveryManifest $source, CanonicalIdentifier $operation): BackupRecoveryOutcomeEvidence
    {
        return BackupRecoveryOutcomeEvidence::record(
            CanonicalIdentifier::generate(), $operation, $source,
            new DateTimeImmutable('2026-01-04T00:00:00Z'), 1, 5, 'evidence:record-counts-1',
            'evidence:verification-1', 'evidence:replay-suppression-1', 'evidence:reconciliation-1', null, null,
        );
    }

    private function exercise(BackupRecoveryManifest $source, CanonicalIdentifier $operation): BackupRecoveryExercise
    {
        $objectives = new BackupRecoveryObjectives('scope:application', 3600, 7200, 'approval:rpo-rto-1', true, true);
        $plan = new BackupRecoveryOperationalPlanMetadata(
            CanonicalIdentifier::generate(), 'scope:application', 'approval:rpo-rto-1',
            'role:recovery-owner', 'incident:recovery-process', 'escalation:operations',
            'priority:foundation-criticality', ['dependency:database'], ['sequence:restore'],
            'runbook:recovery-v1', ['test:restore-exercise'],
        );

        return BackupRecoveryExercise::record(
            CanonicalIdentifier::generate(), $operation, $source, $objectives, $plan,
            new DateTimeImmutable('2026-01-04T00:00:00Z'), 1800, 3600, true, true, true, true, true, true,
        );
    }
}
