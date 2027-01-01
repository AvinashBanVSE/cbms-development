<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRestoreWorkRegistration;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRestoreSafetyEvidence;
use App\Domain\DataGovernance\BackupRestoreSafetyLifecycle;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRestoreWorkRegistrationTest extends TestCase
{
    public function test_backup_restore_is_registered_as_exact_pending_shared_governance_work(): void
    {
        $sourceScope = new GovernanceWorkScope('scope', 'application');
        $targetScope = new GovernanceWorkScope('tenant', 'original');
        $operation = CanonicalIdentifier::generate();
        $manifest = $this->verifiedManifest();
        $plan = BackupRestoreSafetyLifecycle::plan(
            $operation, $manifest, $targetScope->key(), 4,
            $this->evidence($operation, $manifest, $targetScope->key(), 4),
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
        );
        $work = BackupRestoreWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, $sourceScope, $targetScope, 'restore_authority:proof-1',
        );

        self::assertSame(GovernanceWorkKind::BackupOrDisasterRecovery, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame(1, $work->initialVersion());
        self::assertSame($plan->operationId, $work->logicalOperationId);
        self::assertSame($sourceScope, $work->sourceScope);
        self::assertSame($targetScope, $work->targetScope);
        self::assertSame($plan->sourceCutoff, $work->sourceCutoff);
        self::assertContains($plan->reconciliationEvidenceReference, $work->versionReferences);
        self::assertSame([
            'backup:'.$plan->backupId->value,
            'manifest:'.$plan->manifestFingerprint,
            $plan->reconciliationEvidenceReference,
            'target_version:4',
        ], $work->versionReferences);
    }

    public function test_source_and_target_scopes_must_match_the_safe_plan(): void
    {
        $source = new GovernanceWorkScope('scope', 'application');
        $target = new GovernanceWorkScope('tenant', 'original');
        $operation = CanonicalIdentifier::generate();
        $manifest = $this->verifiedManifest();
        $plan = BackupRestoreSafetyLifecycle::plan(
            $operation, $manifest, $target->key(), 1, $this->evidence($operation, $manifest, $target->key(), 1),
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
        );

        foreach ([new GovernanceWorkScope('tenant', 'different'), $source] as $invalidTarget) {
            try {
                BackupRestoreWorkRegistration::preparePending(
                    CanonicalIdentifier::generate(), $plan, $source, $invalidTarget, 'restore_authority:proof-1',
                );
                self::fail('Mismatched backup restore target was registered.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore work registration is unavailable.', $exception->getMessage());
            }
        }

        try {
            BackupRestoreWorkRegistration::preparePending(
                CanonicalIdentifier::generate(), $plan, new GovernanceWorkScope('scope', 'other'),
                $target, 'restore_authority:proof-1',
            );
            self::fail('Backup restore with a mismatched source scope was registered.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup restore work registration is unavailable.', $exception->getMessage());
        }
    }

    public function test_same_scope_recovery_is_allowed_when_manifest_and_plan_bind_that_scope(): void
    {
        $scope = new GovernanceWorkScope('scope', 'application');
        $operation = CanonicalIdentifier::generate();
        $manifest = $this->verifiedManifest();
        $plan = BackupRestoreSafetyLifecycle::plan(
            $operation, $manifest, $scope->key(), 7, $this->evidence($operation, $manifest, $scope->key(), 7),
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
        );
        $work = BackupRestoreWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, $scope, $scope, 'restore_authority:proof-1',
        );

        self::assertSame($scope, $work->sourceScope);
        self::assertSame($scope, $work->targetScope);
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

    private function evidence(
        CanonicalIdentifier $operation,
        BackupRecoveryManifest $source,
        string $context,
        int $version,
    ): BackupRestoreSafetyEvidence {
        return new BackupRestoreSafetyEvidence(
            $operation, $source->backupId, $source->fingerprint(), $context, $version,
            true, true, true, true, true, true, true, true, true, true, true,
            'reconciliation:restore-safety-1',
        );
    }
}
