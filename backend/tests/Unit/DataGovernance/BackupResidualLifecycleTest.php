<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupResidualVerifiedDisposalBinding;
use App\Application\DataGovernance\BackupResidualWorkRegistration;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupResidualEvidence;
use App\Domain\DataGovernance\BackupResidualLifecycle;
use App\Domain\DataGovernance\BackupResidualOutcome;
use App\Domain\DataGovernance\BackupResidualPlan;
use App\Domain\DataGovernance\BackupResidualVerifiedDisposalEvidence;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupResidualLifecycleTest extends TestCase
{
    public function test_records_suppressed_residual_without_claiming_disposal(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();
        $plan = BackupResidualLifecycle::recordPendingResidual(
            $operation,
            $backup,
            $this->evidence($operation, $backup),
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($backup->backupId, $plan->backupId);
        self::assertSame($backup->fingerprint(), $plan->backupManifestFingerprint);
        self::assertSame($backup->scopeReference, $plan->backupScopeReference);
        self::assertSame(BackupResidualOutcome::BACKUP_RESIDUAL_PENDING, $plan->outcome);
        self::assertTrue($plan->normalAccessSuppressed);
        self::assertTrue($plan->backupReusePrevented);
        self::assertTrue($plan->backupResidualPending);
        self::assertTrue($plan->awaitingExternalVerification);
        self::assertFalse($plan->destructionPerformed);
        self::assertFalse($plan->verifiedDisposedWithinDefinedScope);
        self::assertTrue($plan->commonDisposalGovernanceRequired);
    }

    public function test_suppression_and_lawful_follow_up_gates_must_be_verified(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();

        foreach ([
            ['surgicalAlterationUnsafe' => null],
            ['normalAccessSuppressed' => false],
            ['reusePrevented' => null],
            ['suppressionMarkerDurable' => false],
            ['lawfulDeadlineEstablished' => null],
            ['authorizedSanitizationPathEstablished' => false],
            ['destructionVerified' => true],
        ] as $overrides) {
            try {
                BackupResidualLifecycle::recordPendingResidual(
                    $operation,
                    $backup,
                    $this->evidence($operation, $backup, $overrides),
                );
                self::fail('An unresolved backup residual condition was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup residual evidence is not eligible for recording.', $exception->getMessage());
            }
        }
    }

    public function test_evidence_is_bound_to_exact_operation_backup_and_manifest_fingerprint(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();
        $evidence = $this->evidence($operation, $backup);

        foreach ([
            [CanonicalIdentifier::generate(), $backup],
            [$operation, $this->backup()],
        ] as [$attempt, $target]) {
            try {
                BackupResidualLifecycle::recordPendingResidual($attempt, $target, $evidence);
                self::fail('Residual evidence was reused for a different operation or backup.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup residual evidence is not eligible for recording.', $exception->getMessage());
            }
        }
    }

    public function test_missing_or_malformed_scoped_evidence_reference_blocks_recording(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();

        foreach ([
            ['suppressionMarkerEvidenceReference' => ''],
            ['lawfulDeadlineEvidenceReference' => "deadline:\nunsafe"],
            ['authorizedSanitizationPathEvidenceReference' => "path:\xFFunsafe"],
            ['residualAuditEvidenceReference' => 'invalid'],
        ] as $overrides) {
            try {
                BackupResidualLifecycle::recordPendingResidual(
                    $operation,
                    $backup,
                    $this->evidence($operation, $backup, [], $overrides),
                );
                self::fail('Missing or malformed residual evidence reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup residual evidence is not eligible for recording.', $exception->getMessage());
            }
        }
    }

    public function test_group_13_residual_and_disposal_outcomes_have_distinct_values(): void
    {
        $values = array_map(static fn (BackupResidualOutcome $outcome): string => $outcome->value, BackupResidualOutcome::cases());

        self::assertCount(count(array_unique($values)), $values);
        self::assertContains('operationally_removed', $values);
        self::assertContains('access_suppressed', $values);
        self::assertContains('awaiting_external_verification', $values);
        self::assertContains('backup_residual_pending', $values);
        self::assertContains('partially_disposed', $values);
        self::assertContains('verified_disposed_within_defined_scope', $values);
    }

    public function test_pending_residual_uses_the_common_disposal_work_contract(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();
        $plan = BackupResidualLifecycle::recordPendingResidual($operation, $backup, $this->evidence($operation, $backup));
        $scope = new GovernanceWorkScope('scope', 'application');
        $work = BackupResidualWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, $scope, 'authority:disposal-review-1',
        );

        self::assertSame(GovernanceWorkKind::PermanentDisposal, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame($operation, $work->logicalOperationId);
        self::assertSame($scope, $work->sourceScope);
        self::assertNull($work->targetScope);
        self::assertSame($backup->cutoff, $work->sourceCutoff);
        self::assertContains('backup:'.$backup->backupId->value, $work->versionReferences);
        self::assertContains('manifest:'.$backup->fingerprint(), $work->versionReferences);
        self::assertContains('suppression_marker:suppression:marker-1', $work->versionReferences);
        self::assertContains('lawful_deadline:deadline:decision-1', $work->versionReferences);
        self::assertContains('sanitization_path:sanitization:path-1', $work->versionReferences);
        self::assertContains('residual_audit:audit:residual-1', $work->versionReferences);
    }

    public function test_pending_residual_registration_rejects_mismatched_scope(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();
        $plan = BackupResidualLifecycle::recordPendingResidual($operation, $backup, $this->evidence($operation, $backup));

        foreach ([new GovernanceWorkScope('scope', 'other'), new GovernanceWorkScope('tenant', 'application')] as $scope) {
            try {
                BackupResidualWorkRegistration::preparePending(
                    CanonicalIdentifier::generate(), $plan, $scope, 'authority:disposal-review-1',
                );
                self::fail('A residual work item for another scope was prepared.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup residual work registration is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_completed_disposal_outcome_cannot_be_registered_as_a_pending_residual(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();
        $pending = BackupResidualLifecycle::recordPendingResidual($operation, $backup, $this->evidence($operation, $backup));
        $completed = new BackupResidualPlan(
            $pending->operationId,
            $pending->backupId,
            $pending->backupManifestFingerprint,
            $pending->backupScopeReference,
            $pending->backupCutoff,
            $pending->suppressionMarkerEvidenceReference,
            $pending->lawfulDeadlineEvidenceReference,
            $pending->authorizedSanitizationPathEvidenceReference,
            $pending->residualAuditEvidenceReference,
            BackupResidualOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE,
            true,
            true,
            false,
            false,
            true,
            true,
            true,
        );

        try {
            BackupResidualWorkRegistration::preparePending(
                CanonicalIdentifier::generate(), $completed, new GovernanceWorkScope('scope', 'application'),
                'authority:disposal-review-1',
            );
            self::fail('Verified disposal was re-registered as pending residual work.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup residual work registration is unavailable.', $exception->getMessage());
        }
    }

    public function test_pending_registration_requires_external_verification_to_remain_outstanding(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();
        $pending = BackupResidualLifecycle::recordPendingResidual($operation, $backup, $this->evidence($operation, $backup));
        $inconsistent = new BackupResidualPlan(
            $pending->operationId,
            $pending->backupId,
            $pending->backupManifestFingerprint,
            $pending->backupScopeReference,
            $pending->backupCutoff,
            $pending->suppressionMarkerEvidenceReference,
            $pending->lawfulDeadlineEvidenceReference,
            $pending->authorizedSanitizationPathEvidenceReference,
            $pending->residualAuditEvidenceReference,
            $pending->outcome,
            $pending->normalAccessSuppressed,
            $pending->backupReusePrevented,
            $pending->backupResidualPending,
            false,
            false,
            false,
            $pending->commonDisposalGovernanceRequired,
        );

        try {
            BackupResidualWorkRegistration::preparePending(
                CanonicalIdentifier::generate(), $inconsistent, new GovernanceWorkScope('scope', 'application'),
                'authority:disposal-review-1',
            );
            self::fail('Residual work was registered without external verification remaining outstanding.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup residual work registration is unavailable.', $exception->getMessage());
        }
    }

    public function test_verified_disposal_completion_requires_exact_work_and_all_copy_outcomes(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->backup();
        $pending = BackupResidualLifecycle::recordPendingResidual($operation, $backup, $this->evidence($operation, $backup));
        $work = BackupResidualWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $pending, new GovernanceWorkScope('scope', 'application'),
            'authority:disposal-review-1',
        );

        $evidence = $this->verifiedDisposalEvidence($pending);
        $completed = BackupResidualVerifiedDisposalBinding::complete($work, $pending, $evidence);

        self::assertSame(BackupResidualOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE, $completed->outcome);
        self::assertFalse($completed->backupResidualPending);
        self::assertFalse($completed->awaitingExternalVerification);
        self::assertTrue($completed->destructionPerformed);
        self::assertTrue($completed->verifiedDisposedWithinDefinedScope);
        self::assertTrue($completed->normalAccessSuppressed);
        self::assertTrue($completed->backupReusePrevented);
        self::assertTrue($completed->commonDisposalGovernanceRequired);
        self::assertSame($evidence->copyOutcomeEvidenceReference, $completed->verifiedDisposalEvidenceReference);
        self::assertSame($evidence->copyOutcomeFingerprint, $completed->verifiedDisposalOutcomeFingerprint);
        self::assertSame($evidence->verifiedAt, $completed->verifiedDisposedAt);
        self::assertSame(BackupResidualOutcome::BACKUP_RESIDUAL_PENDING, $pending->outcome);
        self::assertTrue($pending->backupResidualPending);

        foreach ([
            ['unresolvedCopyCount' => 1],
            ['verifiedCopyCount' => 1],
            ['requiredCopyCount' => 0],
            ['allRequiredCopiesVerified' => false],
            ['withinDefinedScope' => null],
            ['destructionPerformed' => false],
        ] as $changes) {
            try {
                BackupResidualVerifiedDisposalBinding::complete(
                    $work, $pending, $this->verifiedDisposalEvidence($pending, $changes),
                );
                self::fail('Unverified or unresolved backup residual disposal completed common work.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup residual disposal evidence does not complete registered work.', $exception->getMessage());
            }
        }

        $tamperedWork = new ControlledGovernanceWork(
            $work->workId, $work->logicalOperationId, $work->kind, $work->sourceScope, $work->targetScope,
            hash('sha256', 'different residual selection'), $work->authorityEvidenceReference,
            $work->versionReferences, $work->sourceCutoff, $work->dueAt, $work->expiresAt,
        );
        try {
            BackupResidualVerifiedDisposalBinding::assertCompletes(
                $tamperedWork, $pending, $this->verifiedDisposalEvidence($pending),
            );
            self::fail('Disposal outcome for a different registered residual selection was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup residual disposal evidence does not complete registered work.', $exception->getMessage());
        }
    }

    /** @param array<string, bool|null> $gateOverrides
     * @param  array<string, string>  $referenceOverrides
     */
    private function evidence(
        CanonicalIdentifier $operation,
        BackupRecoveryManifest $backup,
        array $gateOverrides = [],
        array $referenceOverrides = [],
    ): BackupResidualEvidence {
        $gates = array_replace([
            'surgicalAlterationUnsafe' => true,
            'normalAccessSuppressed' => true,
            'reusePrevented' => true,
            'suppressionMarkerDurable' => true,
            'lawfulDeadlineEstablished' => true,
            'authorizedSanitizationPathEstablished' => true,
            'destructionVerified' => false,
        ], $gateOverrides);

        return new BackupResidualEvidence(
            $operation,
            $backup->backupId,
            $backup->fingerprint(),
            $referenceOverrides['suppressionMarkerEvidenceReference'] ?? 'suppression:marker-1',
            $referenceOverrides['lawfulDeadlineEvidenceReference'] ?? 'deadline:decision-1',
            $referenceOverrides['authorizedSanitizationPathEvidenceReference'] ?? 'sanitization:path-1',
            $referenceOverrides['residualAuditEvidenceReference'] ?? 'audit:residual-1',
            $gates['surgicalAlterationUnsafe'],
            $gates['normalAccessSuppressed'],
            $gates['reusePrevented'],
            $gates['suppressionMarkerDurable'],
            $gates['lawfulDeadlineEstablished'],
            $gates['authorizedSanitizationPathEstablished'],
            $gates['destructionVerified'],
        );
    }

    /** @param array<string, mixed> $changes */
    private function verifiedDisposalEvidence(BackupResidualPlan $plan, array $changes = []): BackupResidualVerifiedDisposalEvidence
    {
        $values = array_replace([
            'operationId' => $plan->operationId,
            'backupId' => $plan->backupId,
            'backupManifestFingerprint' => $plan->backupManifestFingerprint,
            'scopeReference' => $plan->backupScopeReference,
            'backupCutoff' => $plan->backupCutoff,
            'suppressionMarkerEvidenceReference' => $plan->suppressionMarkerEvidenceReference,
            'lawfulDeadlineEvidenceReference' => $plan->lawfulDeadlineEvidenceReference,
            'authorizedSanitizationPathEvidenceReference' => $plan->authorizedSanitizationPathEvidenceReference,
            'residualAuditEvidenceReference' => $plan->residualAuditEvidenceReference,
            'copyOutcomeEvidenceReference' => 'evidence:copy-outcomes-1',
            'copyOutcomeFingerprint' => hash('sha256', 'verified-copy-outcomes'),
            'verifiedAt' => new DateTimeImmutable('2026-01-04T00:00:00Z'),
            'requiredCopyCount' => 2,
            'verifiedCopyCount' => 2,
            'unresolvedCopyCount' => 0,
            'normalAccessSuppressed' => true,
            'backupReusePrevented' => true,
            'destructionPerformed' => true,
            'allRequiredCopiesVerified' => true,
            'withinDefinedScope' => true,
        ], $changes);

        return new BackupResidualVerifiedDisposalEvidence(...array_values($values));
    }

    private function backup(): BackupRecoveryManifest
    {
        return new BackupRecoveryManifest(
            CanonicalIdentifier::generate(),
            'scope:application',
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'],
            'format:v2',
            'key:v2',
            'sha256:digest',
            'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'),
            null,
            'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );
    }
}
