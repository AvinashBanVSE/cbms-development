<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryExercise;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRecoveryObjectives;
use App\Domain\DataGovernance\BackupRecoveryOperationalPlanMetadata;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryExerciseTest extends TestCase
{
    public function test_measured_exercise_uses_supplied_objectives_and_preserves_actual_source_binding(): void
    {
        $source = $this->verifiedManifest();
        $exercise = $this->record($source, 1800, 14400, 3600, 28800, true, true, true, true, true, true);

        self::assertSame($source->backupId, $exercise->backupId);
        self::assertSame($source->fingerprint(), $exercise->manifestFingerprint);
        self::assertSame('approval:recovery-objectives-v1', $exercise->objectivesEvidenceReference);
        self::assertSame($source->scopeReference, $exercise->scopeReference);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $exercise->operationalPlanFingerprint);
        self::assertTrue($exercise->meetsApprovedObjectives());
        self::assertTrue($exercise->isReadinessEvidence());
    }

    public function test_over_objective_or_unresolved_safety_results_do_not_prove_readiness(): void
    {
        $source = $this->verifiedManifest();
        $atBoundary = $this->record($source, 3600, 28800, 3600, 28800, true, true, true, true, true, true);
        $over = $this->record($source, 3601, 28800, 3600, 28800, true, true, true, true, true, true);
        // RTO exceeds its own objective while remaining below the looser RPO objective.
        $slow = $this->record($source, 1800, 28801, 36000, 28800, true, true, true, true, true, true);
        // RPO exceeds its own objective while remaining below the looser RTO objective.
        $late = $this->record($source, 3601, 8000, 3600, 28800, true, true, true, true, true, true);
        $unknown = $this->record($source, 1200, 8000, 3600, 28800, true, null, true, true, true, true);

        self::assertTrue($atBoundary->meetsApprovedObjectives());
        self::assertTrue($atBoundary->isReadinessEvidence());
        self::assertFalse($over->meetsApprovedObjectives());
        self::assertFalse($over->isReadinessEvidence());
        self::assertFalse($slow->meetsApprovedObjectives());
        self::assertFalse($slow->isReadinessEvidence());
        self::assertFalse($late->meetsApprovedObjectives());
        self::assertFalse($late->isReadinessEvidence());
        self::assertTrue($unknown->meetsApprovedObjectives());
        self::assertFalse($unknown->isReadinessEvidence());
    }

    public function test_unqualified_source_cannot_support_a_recovery_exercise_record(): void
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );
        try {
            $this->record($manifest, 0, 0, 3600, 28800, true, true, true, true, true, true);
            self::fail('Exercise over an unqualified backup was recorded as evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery exercise source is not qualified.', $exception->getMessage());
        }
    }

    public function test_exercise_cannot_predate_source_manifest_verification(): void
    {
        $source = $this->verifiedManifest();
        try {
            BackupRecoveryExercise::record(
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $source,
                new BackupRecoveryObjectives($source->scopeReference, 0, 0, 'approval:objectives', true, true),
                $this->operationalPlan($source->scopeReference, 'approval:objectives'),
                new DateTimeImmutable('2026-01-02T00:00:00Z'), 0, 0,
                true, true, true, true, true, true,
            );
            self::fail('Recovery exercise predating source verification was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery exercise source is not qualified.', $exception->getMessage());
        }
    }

    public function test_exercise_cannot_use_an_expired_backup_manifest(): void
    {
        $source = $this->verifiedManifestWithExpiry(new DateTimeImmutable('2026-02-01T00:00:00Z'));

        try {
            $this->record($source, 1800, 14400, 3600, 28800, true, true, true, true, true, true);
            self::fail('A recovery exercise over an expired backup was recorded as evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery exercise source is not qualified.', $exception->getMessage());
        }
    }

    public function test_objectives_must_be_reviewed_approved_and_bound_to_source_scope(): void
    {
        $source = $this->verifiedManifest();
        foreach ([
            new BackupRecoveryObjectives('scope:other', 3600, 28800, 'approval:objectives', true, true),
            new BackupRecoveryObjectives($source->scopeReference, 3600, 28800, '', true, true),
            new BackupRecoveryObjectives($source->scopeReference, 3600, 28800, 'approval:objectives', null, true),
            new BackupRecoveryObjectives($source->scopeReference, 3600, 28800, 'approval:objectives', true, false),
        ] as $objectives) {
            try {
                BackupRecoveryExercise::record(
                    CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $source, $objectives,
                    $this->operationalPlan($source->scopeReference, 'approval:objectives'),
                    new DateTimeImmutable('2026-02-01T00:00:00Z'), 1800, 14400,
                    true, true, true, true, true, true,
                );
                self::fail('Unbound or unapproved recovery objectives were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery objectives are not approved for this source.', $exception->getMessage());
            }
        }
    }

    public function test_recovery_exercise_rejects_operational_plan_for_another_scope_or_objectives(): void
    {
        $source = $this->verifiedManifest();
        $objectives = new BackupRecoveryObjectives(
            $source->scopeReference, 3600, 28800, 'approval:recovery-objectives-v1', true, true,
        );

        foreach ([
            $this->operationalPlan('scope:other', $objectives->approvalEvidenceReference),
            $this->operationalPlan($source->scopeReference, 'approval:other-objectives'),
        ] as $plan) {
            try {
                BackupRecoveryExercise::record(
                    CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $source, $objectives, $plan,
                    new DateTimeImmutable('2026-02-01T00:00:00Z'), 1800, 14400,
                    true, true, true, true, true, true,
                );
                self::fail('A recovery exercise accepted an unrelated operational plan.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery operational plan is not bound to this source.', $exception->getMessage());
            }
        }
    }

    public function test_objective_scope_and_approval_reference_reject_control_or_malformed_text(): void
    {
        $source = $this->verifiedManifest();
        foreach ([
            new BackupRecoveryObjectives("scope:\napplication", 3600, 28800, 'approval:objectives', true, true),
            new BackupRecoveryObjectives($source->scopeReference, 3600, 28800, "approval:\0objectives", true, true),
            new BackupRecoveryObjectives($source->scopeReference, 3600, 28800, "approval:\xFFobjectives", true, true),
        ] as $objectives) {
            self::assertFalse($objectives->passesFor($objectives->scopeReference));
        }
    }

    public function test_exercise_rejects_control_or_malformed_objective_references(): void
    {
        $source = $this->verifiedManifest();
        foreach (["approval:\nobjectives", "approval:\0objectives", "approval:\xFFobjectives"] as $reference) {
            $objectives = new BackupRecoveryObjectives($source->scopeReference, 3600, 28800, $reference, true, true);
            try {
                BackupRecoveryExercise::record(
                    CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $source, $objectives,
                    $this->operationalPlan($source->scopeReference, 'approval:recovery-objectives-v1'),
                    new DateTimeImmutable('2026-02-01T00:00:00Z'), 1800, 14400,
                    true, true, true, true, true, true,
                );
                self::fail('Malformed exercise objective evidence reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery objectives are not approved for this source.', $exception->getMessage());
            }
        }
    }

    private function record(
        BackupRecoveryManifest $source,
        int $rpo,
        int $rto,
        int $approvedRpo,
        int $approvedRto,
        ?bool $integrity,
        ?bool $continuity,
        ?bool $history,
        ?bool $fences,
        ?bool $sideEffects,
        ?bool $recorded,
    ): BackupRecoveryExercise {
        return BackupRecoveryExercise::record(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $source,
            new BackupRecoveryObjectives(
                $source->scopeReference, $approvedRpo, $approvedRto, 'approval:recovery-objectives-v1', true, true,
            ), $this->operationalPlan($source->scopeReference, 'approval:recovery-objectives-v1'),
            new DateTimeImmutable('2026-02-01T00:00:00Z'), $rpo, $rto,
            $integrity, $continuity, $history, $fences, $sideEffects, $recorded,
        );
    }

    private function operationalPlan(string $scopeReference, string $objectivesReference = 'approval:recovery-objectives-v1'): BackupRecoveryOperationalPlanMetadata
    {
        return new BackupRecoveryOperationalPlanMetadata(
            CanonicalIdentifier::generate(), $scopeReference, $objectivesReference,
            'role:recovery-owner', 'incident:recovery-process', 'escalation:operations',
            'priority:foundation-criticality', ['dependency:database'], ['sequence:restore'],
            'runbook:recovery-v1', ['test:restore-exercise'],
        );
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

    private function verifiedManifestWithExpiry(DateTimeImmutable $expiresAt): BackupRecoveryManifest
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), $expiresAt, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }
}
