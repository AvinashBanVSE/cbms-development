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
        $plan = BackupRecoveryFailureLifecycle::plan(
            CanonicalIdentifier::generate(), $prior, new BackupRecoveryFailureEvidence(true, true, true, true, true),
        );

        self::assertSame($prior->backupId, $plan->priorBackupId);
        self::assertSame($prior->fingerprint(), $plan->priorManifestFingerprint);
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
            $values = array_fill_keys($fields, true);
            $values[$failed] = null;
            try {
                BackupRecoveryFailureLifecycle::plan(
                    CanonicalIdentifier::generate(), $this->verifiedManifest(),
                    new BackupRecoveryFailureEvidence(...array_values($values)),
                );
                self::fail("Unresolved recovery failure fact {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery failure is not eligible for closure.', $exception->getMessage());
            }
        }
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
