<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryFailureEvidence;
use App\Domain\DataGovernance\BackupRecoveryFailureLifecycle;
use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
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
        self::assertSame('evidence:failure-outcome', $plan->failureOutcomeEvidenceReference);
        self::assertSame('evidence:coverage-gap', $plan->coverageGapEvidenceReference);
        self::assertSame('evidence:operations-alert', $plan->operationsAlertEvidenceReference);
        self::assertSame('evidence:failure-audit', $plan->failureAuditReference);
        self::assertTrue($plan->retainPriorCoverage);
        self::assertTrue($plan->alertAuthorizedOperations);
        self::assertTrue($plan->replacementCoverageRequired);
        self::assertTrue($plan->failedAttemptIsNotQualifiedBackup);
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
