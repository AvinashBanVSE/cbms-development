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
            $operation, $source, 'tenant:original', 12, $this->evidence(),
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($source->backupId, $plan->backupId);
        self::assertSame($source->fingerprint(), $plan->manifestFingerprint);
        self::assertSame($source->cutoff, $plan->sourceCutoff);
        self::assertSame($source->scopeReference, $plan->sourceScopeReference);
        self::assertSame('tenant:original', $plan->destinationContext);
        self::assertSame(12, $plan->expectedTargetVersion);
        self::assertTrue($plan->restrictedStagingRequired);
        self::assertTrue($plan->externalEffectsInhibited);
        self::assertTrue($plan->replaySuppressionRequired);
        self::assertTrue($plan->publicationAuthorityRequiredSeparately);
    }

    public function test_every_unresolved_recovery_safety_fact_fails_closed(): void
    {
        $fields = [
            'recoveryAuthorityCurrent', 'independentRevocationAndDisposalFencesReconciled',
            'currentRestrictionsAndHoldsApplied', 'pendingExternalOperationsReplaySuppressed',
            'historyAuditAndLedgerReconciled', 'tenantIdentityAndOwnershipPreserved', 'sideEffectsInhibited',
            'targetConflictChecked', 'auditAvailable',
        ];
        foreach ($fields as $failed) {
            $values = array_fill_keys($fields, true);
            $values[$failed] = null;
            try {
                BackupRestoreSafetyLifecycle::plan(
                    CanonicalIdentifier::generate(), $this->verifiedManifest(), 'tenant:original', 1,
                    new BackupRestoreSafetyEvidence(...array_values($values)),
                );
                self::fail("Unresolved restore safety fact {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
            }
        }
    }

    public function test_unqualified_backup_and_invalid_destination_or_version_are_rejected(): void
    {
        foreach ([[$this->unverifiedManifest(), 'tenant:original', 1],
            [$this->verifiedManifest(), '', 1], [$this->verifiedManifest(), 'tenant:original', -1]] as [$source, $context, $version]) {
            try {
                BackupRestoreSafetyLifecycle::plan(
                    CanonicalIdentifier::generate(), $source, $context, $version, $this->evidence(),
                );
                self::fail('Unqualified backup restore plan was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup restore is not safe to stage.', $exception->getMessage());
            }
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

    private function manifestEvidence(): BackupRecoveryManifestEvidence
    {
        return new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true);
    }

    private function evidence(): BackupRestoreSafetyEvidence
    {
        return new BackupRestoreSafetyEvidence(true, true, true, true, true, true, true, true, true);
    }
}
