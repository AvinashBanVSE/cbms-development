<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\BackupRecoveryFailureWorkRegistration;
use App\Domain\DataGovernance\BackupRecoveryCoverageReplacementEvidence;
use App\Domain\DataGovernance\BackupRecoveryFailureEvidence;
use App\Domain\DataGovernance\BackupRecoveryFailureLifecycle;
use App\Domain\DataGovernance\BackupRecoveryFailurePlan;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryFailureLifecycleTest extends TestCase
{
    public function test_definitive_failure_keeps_prior_qualified_coverage_and_requires_replacement(): void
    {
        $prior = $this->verifiedManifest();
        $failedAttempt = CanonicalIdentifier::generate();
        $plan = BackupRecoveryFailureLifecycle::plan(
            $failedAttempt, $prior, $this->evidence($failedAttempt, $prior),
        );

        self::assertSame($prior->backupId, $plan->priorBackupId);
        self::assertSame($prior->fingerprint(), $plan->priorManifestFingerprint);
        self::assertSame($prior->cutoff, $plan->priorBackupCutoff);
        self::assertSame('evidence:failure-outcome', $plan->failureOutcomeEvidenceReference);
        self::assertSame('evidence:coverage-gap', $plan->coverageGapEvidenceReference);
        self::assertSame('evidence:operations-alert', $plan->operationsAlertEvidenceReference);
        self::assertSame('evidence:failure-audit', $plan->failureAuditReference);
        self::assertTrue($plan->retainPriorCoverage);
        self::assertTrue($plan->alertAuthorizedOperations);
        self::assertTrue($plan->replacementCoverageRequired);
        self::assertTrue($plan->failedAttemptIsNotQualifiedBackup);
        self::assertFalse($plan->replacementCoverageVerified);
    }

    public function test_definitive_failure_registers_common_pending_recovery_work_without_releasing_prior_coverage(): void
    {
        $prior = $this->verifiedManifest();
        $failedAttempt = CanonicalIdentifier::generate();
        $plan = BackupRecoveryFailureLifecycle::plan(
            $failedAttempt, $prior, $this->evidence($failedAttempt, $prior),
        );
        $scope = new GovernanceWorkScope('scope', 'application');
        $work = BackupRecoveryFailureWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, $scope, 'authority:recovery-review-1',
        );

        self::assertSame(GovernanceWorkKind::BackupOrDisasterRecovery, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame($failedAttempt, $work->logicalOperationId);
        self::assertSame($scope, $work->sourceScope);
        self::assertNull($work->targetScope);
        self::assertSame($prior->cutoff, $work->sourceCutoff);
        self::assertContains('prior_backup:'.$prior->backupId->value, $work->versionReferences);
        self::assertContains('prior_manifest:'.$prior->fingerprint(), $work->versionReferences);
        self::assertContains('failure_outcome:evidence:failure-outcome', $work->versionReferences);
        self::assertContains('coverage_gap:evidence:coverage-gap', $work->versionReferences);
        self::assertContains('operations_alert:evidence:operations-alert', $work->versionReferences);
        self::assertContains('failure_audit:evidence:failure-audit', $work->versionReferences);
        self::assertTrue($plan->retainPriorCoverage);
        self::assertFalse($plan->replacementCoverageVerified);
    }

    public function test_failure_work_registration_rejects_another_scope(): void
    {
        $prior = $this->verifiedManifest();
        $failedAttempt = CanonicalIdentifier::generate();
        $plan = BackupRecoveryFailureLifecycle::plan(
            $failedAttempt, $prior, $this->evidence($failedAttempt, $prior),
        );

        try {
            BackupRecoveryFailureWorkRegistration::preparePending(
                CanonicalIdentifier::generate(), $plan, new GovernanceWorkScope('scope', 'other'),
                'authority:recovery-review-1',
            );
            self::fail('Backup failure work was registered for a different logical scope.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery failure work registration is unavailable.', $exception->getMessage());
        }
    }

    public function test_verified_replacement_coverage_is_bound_without_releasing_prior_backup(): void
    {
        $prior = $this->verifiedManifest();
        $failedAttempt = CanonicalIdentifier::generate();
        $failurePlan = BackupRecoveryFailureLifecycle::plan(
            $failedAttempt, $prior, $this->evidence($failedAttempt, $prior),
        );
        $replacement = $this->verifiedManifest();
        $replacementEvidence = $this->replacementEvidence($failurePlan, $replacement);

        $plan = BackupRecoveryFailureLifecycle::recordReplacementCoverage(
            $failurePlan, $replacement, $replacementEvidence,
        );

        self::assertTrue($plan->retainPriorCoverage);
        self::assertTrue($plan->replacementCoverageRequired);
        self::assertTrue($plan->replacementCoverageVerified);
        self::assertSame($replacement->backupId, $plan->replacementBackupId);
        self::assertSame($replacement->fingerprint(), $plan->replacementManifestFingerprint);
        self::assertSame('evidence:coverage-gap', $plan->replacementCoverageGapEvidenceReference);
        self::assertSame('evidence:replacement-coverage', $plan->replacementCoverageEvidenceReference);
        self::assertSame('evidence:dependency-chain', $plan->replacementDependencyChainEvidenceReference);
        self::assertSame('evidence:hold-review', $plan->replacementHoldReviewEvidenceReference);

        try {
            BackupRecoveryFailureWorkRegistration::preparePending(
                CanonicalIdentifier::generate(), $plan, new GovernanceWorkScope('scope', 'application'),
                'authority:recovery-review-1',
            );
            self::fail('A replacement-covered failure was registered again as initial pending recovery work.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery failure work registration is unavailable.', $exception->getMessage());
        }

        $nextReplacement = $this->verifiedManifest();
        try {
            BackupRecoveryFailureLifecycle::recordReplacementCoverage(
                $plan, $nextReplacement, $this->replacementEvidence($plan, $nextReplacement),
            );
            self::fail('A verified replacement plan was overwritten.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Replacement backup recovery coverage is not verified.', $exception->getMessage());
        }
    }

    public function test_unqualified_unbound_or_unresolved_replacement_coverage_is_rejected(): void
    {
        $prior = $this->verifiedManifest();
        $failedAttempt = CanonicalIdentifier::generate();
        $failurePlan = BackupRecoveryFailureLifecycle::plan(
            $failedAttempt, $prior, $this->evidence($failedAttempt, $prior),
        );
        $replacement = $this->verifiedManifest();

        foreach ([
            $this->replacementEvidence($failurePlan, $replacement, ['replacementCoverageVerified' => null]),
            $this->replacementEvidence($failurePlan, $replacement, ['retainedDependencyChainRecoverable' => null]),
            $this->replacementEvidence($failurePlan, $replacement, ['holdsAndLegalRequirementsChecked' => null]),
            $this->replacementEvidence($failurePlan, $replacement, ['replacementAuditAvailable' => null]),
            $this->replacementEvidence($failurePlan, $replacement, [], 'evidence:other-failure'),
            $this->replacementEvidence($failurePlan, $replacement, [], null, ['replacementCoverageEvidenceReference' => "evidence:\nunsafe"]),
            $this->replacementEvidence($failurePlan, $replacement, [], null, [], 'evidence:other-gap'),
        ] as $evidence) {
            try {
                BackupRecoveryFailureLifecycle::recordReplacementCoverage($failurePlan, $replacement, $evidence);
                self::fail('Unresolved or unbound replacement coverage was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Replacement backup recovery coverage is not verified.', $exception->getMessage());
            }
        }

        try {
            BackupRecoveryFailureLifecycle::recordReplacementCoverage(
                $failurePlan, $this->verifiedManifest('scope:other'), $this->replacementEvidence($failurePlan, $replacement),
            );
            self::fail('Replacement backup for another scope was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Replacement backup recovery coverage is not verified.', $exception->getMessage());
        }

        $unqualifiedReplacement = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );
        try {
            BackupRecoveryFailureLifecycle::recordReplacementCoverage(
                $failurePlan, $unqualifiedReplacement, $this->replacementEvidence($failurePlan, $unqualifiedReplacement),
            );
            self::fail('Unqualified replacement backup was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Replacement backup recovery coverage is not verified.', $exception->getMessage());
        }
    }

    public function test_uncertain_attempt_or_unresolved_continuity_fact_cannot_be_closed_as_failure(): void
    {
        $fields = [
            'attemptOutcomeDefinitivelyFailed', 'priorCoverageStillRecoverable', 'coverageGapRecorded',
            'authorizedOperationsAlertAvailable', 'failureAuditAvailable',
        ];
        foreach ($fields as $failed) {
            $failedAttempt = CanonicalIdentifier::generate();
            $prior = $this->verifiedManifest();
            try {
                BackupRecoveryFailureLifecycle::plan(
                    $failedAttempt, $prior, $this->evidence($failedAttempt, $prior, [$failed => null]),
                );
                self::fail("Unresolved recovery failure fact {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery failure is not eligible for closure.', $exception->getMessage());
            }
        }
    }

    public function test_failure_evidence_cannot_be_reused_for_another_attempt_or_prior_manifest(): void
    {
        $attempt = CanonicalIdentifier::generate();
        $prior = $this->verifiedManifest();
        $evidence = $this->evidence($attempt, $prior);

        foreach ([
            [CanonicalIdentifier::generate(), $prior],
            [$attempt, $this->verifiedManifest()],
        ] as [$otherAttempt, $otherPrior]) {
            try {
                BackupRecoveryFailureLifecycle::plan($otherAttempt, $otherPrior, $evidence);
                self::fail('Recovery failure evidence was reused for another attempt or prior manifest.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery failure is not eligible for closure.', $exception->getMessage());
            }
        }
    }

    public function test_missing_or_malformed_failure_reconciliation_references_block_closure(): void
    {
        $fields = [
            'failureOutcomeEvidenceReference', 'coverageGapEvidenceReference',
            'operationsAlertEvidenceReference', 'failureAuditReference',
        ];

        foreach ($fields as $field) {
            $attempt = CanonicalIdentifier::generate();
            $prior = $this->verifiedManifest();
            foreach (['', "evidence:\nmissing", "evidence:\xFFinvalid"] as $invalid) {
                $evidence = $this->evidence($attempt, $prior, [], [$field => $invalid]);
                try {
                    BackupRecoveryFailureLifecycle::plan($attempt, $prior, $evidence);
                    self::fail("Malformed recovery reference {$field} was accepted.");
                } catch (InvalidArgumentException $exception) {
                    self::assertSame('Backup recovery failure is not eligible for closure.', $exception->getMessage());
                }
            }
        }
    }

    /**
     * @param  array<string, ?bool>  $gateOverrides
     * @param  array<string, string>  $referenceOverrides
     */
    private function evidence(
        CanonicalIdentifier $attempt,
        BackupRecoveryManifest $prior,
        array $gateOverrides = [],
        array $referenceOverrides = [],
    ): BackupRecoveryFailureEvidence {
        $fields = array_replace(array_fill_keys([
            'attemptOutcomeDefinitivelyFailed', 'priorCoverageStillRecoverable', 'coverageGapRecorded',
            'authorizedOperationsAlertAvailable', 'failureAuditAvailable',
        ], true), $gateOverrides);

        return new BackupRecoveryFailureEvidence(
            $attempt,
            $prior->backupId,
            $prior->fingerprint(),
            $referenceOverrides['failureOutcomeEvidenceReference'] ?? 'evidence:failure-outcome',
            $referenceOverrides['coverageGapEvidenceReference'] ?? 'evidence:coverage-gap',
            $referenceOverrides['operationsAlertEvidenceReference'] ?? 'evidence:operations-alert',
            $referenceOverrides['failureAuditReference'] ?? 'evidence:failure-audit',
            ...array_values($fields),
        );
    }

    /**
     * @param  array<string, ?bool>  $gateOverrides
     * @param  array<string, string>  $referenceOverrides
     */
    private function replacementEvidence(
        BackupRecoveryFailurePlan $failurePlan,
        BackupRecoveryManifest $replacement,
        array $gateOverrides = [],
        ?string $failedAttemptEvidenceReference = null,
        array $referenceOverrides = [],
        ?string $coverageGapEvidenceReference = null,
    ): BackupRecoveryCoverageReplacementEvidence {
        $gates = array_replace([
            'replacementCoverageVerified' => true,
            'retainedDependencyChainRecoverable' => true,
            'holdsAndLegalRequirementsChecked' => true,
            'replacementAuditAvailable' => true,
        ], $gateOverrides);

        return new BackupRecoveryCoverageReplacementEvidence(
            $failedAttemptEvidenceReference ?? $failurePlan->failureOutcomeEvidenceReference,
            $coverageGapEvidenceReference ?? $failurePlan->coverageGapEvidenceReference,
            $failurePlan->priorManifestFingerprint,
            $replacement->fingerprint(),
            $referenceOverrides['replacementCoverageEvidenceReference'] ?? 'evidence:replacement-coverage',
            $referenceOverrides['dependencyChainEvidenceReference'] ?? 'evidence:dependency-chain',
            $referenceOverrides['holdAndLegalReviewEvidenceReference'] ?? 'evidence:hold-review',
            ...array_values($gates),
        );
    }

    private function verifiedManifest(string $scopeReference = 'scope:application'): BackupRecoveryManifest
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), $scopeReference, new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }
}
