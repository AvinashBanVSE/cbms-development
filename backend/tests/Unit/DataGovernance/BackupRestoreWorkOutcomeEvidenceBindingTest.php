<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRestoreWorkOutcomeEvidenceBinding;
use App\Application\DataGovernance\BackupRestoreWorkRegistration;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRestoreSafetyEvidence;
use App\Domain\DataGovernance\BackupRestoreSafetyLifecycle;
use App\Domain\DataGovernance\BackupRestoreSafetyPlan;
use App\Domain\DataGovernance\BackupRestoreWorkOutcomeEvidence;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRestoreWorkOutcomeEvidenceBindingTest extends TestCase
{
    public function test_verified_staging_outcome_binds_to_the_exact_registered_work(): void
    {
        [$plan, $work] = $this->registeredWork();

        BackupRestoreWorkOutcomeEvidenceBinding::assertMatches($work, $plan, $this->outcome($plan));
        self::assertSame($plan->destinationContext, $work->targetScope?->key());
    }

    public function test_new_staging_target_with_version_zero_can_record_a_verified_outcome(): void
    {
        [$plan, $work] = $this->registeredWork(0);

        self::assertSame(0, $plan->expectedTargetVersion);
        self::assertContains('target_version:0', $work->versionReferences);
        BackupRestoreWorkOutcomeEvidenceBinding::assertMatches($work, $plan, $this->outcome($plan));
    }

    public function test_negative_target_version_cannot_be_recorded_as_restore_outcome_evidence(): void
    {
        [$plan] = $this->registeredWork();

        try {
            $this->outcome($plan, ['expectedTargetVersion' => -1]);
            self::fail('Negative target version was accepted as restore outcome evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup restore work outcome evidence is unavailable.', $exception->getMessage());
        }
    }

    public function test_changed_selection_or_unresolved_safety_facts_cannot_complete_work(): void
    {
        [$plan, $work] = $this->registeredWork();
        foreach ([
            ['expectedTargetVersion' => $plan->expectedTargetVersion + 1],
            ['destinationContext' => 'tenant:other'],
            ['integrityVerified' => false],
            ['externalEffectsInhibited' => null],
            ['replaySuppressionApplied' => false],
            ['occurredAt' => new DateTimeImmutable('2025-12-31T23:59:59Z')],
        ] as $changes) {
            try {
                BackupRestoreWorkOutcomeEvidenceBinding::assertMatches($work, $plan, $this->outcome($plan, $changes));
                self::fail('Changed or unresolved restore outcome evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore work outcome evidence does not match registered work.', $exception->getMessage());
            }
        }

        $tamperedWork = new ControlledGovernanceWork(
            $work->workId, $work->logicalOperationId, $work->kind, $work->sourceScope, $work->targetScope,
            hash('sha256', 'different backup restore selection'), $work->authorityEvidenceReference,
            $work->versionReferences, $work->sourceCutoff, $work->dueAt, $work->expiresAt,
        );
        try {
            BackupRestoreWorkOutcomeEvidenceBinding::assertMatches($tamperedWork, $plan, $this->outcome($plan));
            self::fail('Outcome for work with a changed selection fingerprint was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup restore work outcome evidence does not match registered work.', $exception->getMessage());
        }
    }

    /** @return array{BackupRestoreSafetyPlan, ControlledGovernanceWork} */
    private function registeredWork(int $expectedTargetVersion = 4): array
    {
        $source = $this->verifiedManifest();
        $operation = CanonicalIdentifier::generate();
        $sourceScope = new GovernanceWorkScope('scope', 'application');
        $targetScope = new GovernanceWorkScope('tenant', 'original');
        $plan = BackupRestoreSafetyLifecycle::plan(
            $operation,
            $source,
            $targetScope->key(),
            $expectedTargetVersion,
            new BackupRestoreSafetyEvidence(
                $operation, $source->backupId, $source->fingerprint(), $targetScope->key(), $expectedTargetVersion,
                true, true, true, true, true, true, true, true, true, true, true,
                'reconciliation:restore-safety-1',
            ),
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
        );
        $work = BackupRestoreWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, $sourceScope, $targetScope, 'restore_authority:proof-1',
        );

        return [$plan, $work];
    }

    /** @param array<string, mixed> $changes */
    private function outcome(BackupRestoreSafetyPlan $plan, array $changes = []): BackupRestoreWorkOutcomeEvidence
    {
        return new BackupRestoreWorkOutcomeEvidence(...array_values(array_replace([
            'operationId' => $plan->operationId,
            'backupId' => $plan->backupId,
            'manifestFingerprint' => $plan->manifestFingerprint,
            'reconciliationEvidenceReference' => $plan->reconciliationEvidenceReference,
            'sourceCutoff' => $plan->sourceCutoff,
            'destinationContext' => $plan->destinationContext,
            'expectedTargetVersion' => $plan->expectedTargetVersion,
            'stagingEvidenceReference' => 'staging:restore-outcome-1',
            'occurredAt' => new DateTimeImmutable('2026-01-05T00:00:00Z'),
            'integrityVerified' => true,
            'externalEffectsInhibited' => true,
            'replaySuppressionApplied' => true,
        ], $changes)));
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
}
