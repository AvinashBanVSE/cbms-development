<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRestoreSafetyEvidence;
use App\Domain\DataGovernance\BackupRestoreSafetyLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRestoreSafetyLifecycleTest extends TestCase
{
    public function test_qualified_backup_is_planned_only_for_fenced_restricted_staging(): void
    {
        $source = $this->verifiedManifest();
        $operation = CanonicalIdentifier::generate();
        $plan = BackupRestoreSafetyLifecycle::plan(
            $operation, $source, 'tenant:original', 12,
            $this->evidence($operation, $source, 'tenant:original', 12),
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($source->backupId, $plan->backupId);
        self::assertSame($source->fingerprint(), $plan->manifestFingerprint);
        self::assertSame('reconciliation:restore-safety-1', $plan->reconciliationEvidenceReference);
        self::assertSame($source->cutoff, $plan->sourceCutoff);
        self::assertSame($source->scopeReference, $plan->sourceScopeReference);
        self::assertSame('tenant:original', $plan->destinationContext);
        self::assertSame(12, $plan->expectedTargetVersion);
        self::assertTrue($plan->restrictedStagingRequired);
        self::assertTrue($plan->externalEffectsInhibited);
        self::assertTrue($plan->replaySuppressionRequired);
        self::assertTrue($plan->publicationAuthorityRequiredSeparately);
        self::assertTrue($plan->requiresCurrentRestrictionAndHoldRevalidation);
        self::assertTrue($plan->requiresIndependentRevocationAndDisposalFenceReconciliation);
        self::assertTrue($plan->requiresDisposalMarkersAndBackupResidualReconciliation);
        self::assertTrue($plan->requiresCredentialAndSetupProofReconciliation);
    }

    public function test_every_unresolved_recovery_safety_fact_fails_closed(): void
    {
        $fields = [
            'recoveryAuthorityCurrent', 'independentRevocationAndDisposalFencesReconciled',
            'disposalMarkersAndBackupResidualsReconciled',
            'affectedCredentialsAndSetupProofsReconciled', 'currentRestrictionsAndHoldsApplied',
            'pendingExternalOperationsReplaySuppressed',
            'historyAuditAndLedgerReconciled', 'tenantIdentityAndOwnershipPreserved', 'sideEffectsInhibited',
            'targetConflictChecked', 'auditAvailable',
        ];
        foreach ($fields as $failed) {
            $operation = CanonicalIdentifier::generate();
            $source = $this->verifiedManifest();
            try {
                BackupRestoreSafetyLifecycle::plan(
                    $operation, $source, 'tenant:original', 1,
                    $this->evidence($operation, $source, 'tenant:original', 1, [$failed => null]),
                    new DateTimeImmutable('2026-01-04T00:00:00Z'),
                );
                self::fail("Unresolved restore safety fact {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
            }
        }
    }

    public function test_restore_safety_evidence_cannot_be_reused_for_another_operation_or_destination(): void
    {
        $source = $this->verifiedManifest();
        $operation = CanonicalIdentifier::generate();
        $evidence = $this->evidence($operation, $source, 'tenant:original', 12);

        foreach ([
            [CanonicalIdentifier::generate(), 'tenant:original', 12],
            [$operation, 'tenant:other', 12],
            [$operation, 'tenant:original', 13],
        ] as [$attemptOperation, $context, $version]) {
            try {
                BackupRestoreSafetyLifecycle::plan(
                    $attemptOperation, $source, $context, $version, $evidence,
                    new DateTimeImmutable('2026-01-04T00:00:00Z'),
                );
                self::fail('Restore safety evidence was reused for another operation, destination, or version.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
            }
        }
    }

    public function test_unqualified_backup_and_invalid_destination_or_version_are_rejected(): void
    {
        foreach ([[$this->unverifiedManifest(), 'tenant:original', 1],
            [$this->verifiedManifest(), '', 1], [$this->verifiedManifest(), 'tenant:original', -1]] as [$source, $context, $version]) {
            $operation = CanonicalIdentifier::generate();
            try {
                BackupRestoreSafetyLifecycle::plan(
                    $operation, $source, $context, $version,
                    $this->evidence($operation, $source, $context, $version),
                    new DateTimeImmutable('2026-01-04T00:00:00Z'),
                );
                self::fail('Unqualified backup restore plan was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
            }
        }
    }

    public function test_control_characters_and_invalid_utf8_in_destination_are_rejected(): void
    {
        foreach (["tenant:\noriginal", "tenant:\0original", "tenant:\xFForiginal"] as $context) {
            $operation = CanonicalIdentifier::generate();
            $source = $this->verifiedManifest();
            try {
                BackupRestoreSafetyLifecycle::plan(
                    $operation, $source, $context, 1, $this->evidence($operation, $source, $context, 1),
                    new DateTimeImmutable('2026-01-04T00:00:00Z'),
                );
                self::fail('Control or malformed text was accepted as restore destination.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
            }
        }
    }

    public function test_missing_or_malformed_reconciliation_evidence_reference_fails_closed(): void
    {
        foreach (['', "reconciliation:\nunsafe", "reconciliation:\xFFunsafe"] as $reference) {
            $operation = CanonicalIdentifier::generate();
            $source = $this->verifiedManifest();
            try {
                BackupRestoreSafetyLifecycle::plan(
                    $operation, $source, 'tenant:original', 1,
                    $this->evidence($operation, $source, 'tenant:original', 1, [], $reference),
                    new DateTimeImmutable('2026-01-04T00:00:00Z'),
                );
                self::fail('Missing or malformed reconciliation evidence reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
            }
        }
    }

    public function test_expired_backup_cannot_be_staged_for_restore(): void
    {
        $manifest = $this->manifestWithExpiry(new DateTimeImmutable('2026-01-05T00:00:00Z'));
        $operation = CanonicalIdentifier::generate();

        try {
            BackupRestoreSafetyLifecycle::plan(
                $operation, $manifest, 'tenant:original', 1,
                $this->evidence($operation, $manifest, 'tenant:original', 1),
                new DateTimeImmutable('2026-01-05T00:00:00Z'),
            );
            self::fail('An expired backup was accepted for restore staging.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
        }
    }

    public function test_restore_cannot_be_evaluated_before_the_source_manifest_was_verified(): void
    {
        $source = $this->verifiedManifest();
        $operation = CanonicalIdentifier::generate();

        try {
            BackupRestoreSafetyLifecycle::plan(
                $operation,
                $source,
                'tenant:original',
                1,
                $this->evidence($operation, $source, 'tenant:original', 1),
                new DateTimeImmutable('2026-01-02T23:59:59Z'),
            );
            self::fail('Restore staging was evaluated before source verification completed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
        }
    }

    private function unverifiedManifest(): BackupRecoveryManifest
    {
        return new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref', $this->manifestEvidence(),
        );
    }

    private function verifiedManifest(): BackupRecoveryManifest
    {
        $manifest = $this->unverifiedManifest();

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function manifestWithExpiry(DateTimeImmutable $expiresAt): BackupRecoveryManifest
    {
        $manifest = new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), $expiresAt, 'hold-evidence:ref', $this->manifestEvidence(),
        );

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function manifestEvidence(): BackupRecoveryManifestEvidence
    {
        return new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true);
    }

    private function evidence(
        CanonicalIdentifier $operation,
        BackupRecoveryManifest $source,
        string $context,
        int $version,
        array $overrides = [],
        string $evidenceReference = 'reconciliation:restore-safety-1',
    ): BackupRestoreSafetyEvidence {
        $fields = array_fill_keys([
            'recoveryAuthorityCurrent', 'independentRevocationAndDisposalFencesReconciled',
            'disposalMarkersAndBackupResidualsReconciled',
            'affectedCredentialsAndSetupProofsReconciled', 'currentRestrictionsAndHoldsApplied',
            'pendingExternalOperationsReplaySuppressed',
            'historyAuditAndLedgerReconciled', 'tenantIdentityAndOwnershipPreserved', 'sideEffectsInhibited',
            'targetConflictChecked', 'auditAvailable',
        ], true);
        $fields = array_replace($fields, $overrides);

        return new BackupRestoreSafetyEvidence(
            $operation, $source->backupId, $source->fingerprint(), $context, $version,
            ...array_merge(array_values($fields), [$evidenceReference]),
        );
    }
}
