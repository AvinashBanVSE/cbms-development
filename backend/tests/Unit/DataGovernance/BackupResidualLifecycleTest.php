<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupResidualEvidence;
use App\Domain\DataGovernance\BackupResidualLifecycle;
use App\Domain\DataGovernance\BackupResidualOutcome;
use App\Shared\Identity\CanonicalIdentifier;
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

    /** @param array<string, bool|null> $gateOverrides
     *  @param array<string, string> $referenceOverrides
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

    private function backup(): BackupRecoveryManifest
    {
        return new BackupRecoveryManifest(
            CanonicalIdentifier::generate(),
            'scope:application',
            new \DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'],
            'format:v2',
            'key:v2',
            'sha256:digest',
            'location:registered',
            new \DateTimeImmutable('2026-01-02T00:00:00Z'),
            null,
            'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );
    }
}
