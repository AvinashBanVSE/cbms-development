<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Domain\DataGovernance\BackupRecoveryRetirementEvidence;
use App\Domain\DataGovernance\BackupRecoveryRetirementLifecycle;
use App\Domain\DataGovernance\PreservationHoldCoverage;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryRetirementLifecycleTest extends TestCase
{
    public function test_complete_preflight_preserves_common_disposal_and_destruction_gates(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->verifiedManifest();
        $replacement = $this->verifiedManifest();
        $plan = BackupRecoveryRetirementLifecycle::plan(
            $operation, $backup, $replacement, $this->evidence($operation, $backup, $replacement),
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($backup->backupId, $plan->backupId);
        self::assertSame($backup->fingerprint(), $plan->backupManifestFingerprint);
        self::assertSame($replacement->backupId, $plan->replacementBackupId);
        self::assertSame($replacement->fingerprint(), $plan->replacementManifestFingerprint);
        self::assertSame('retention:decision-1', $plan->retentionDecisionEvidenceReference);
        self::assertSame('dependency:chain-review-1', $plan->dependencyChainEvidenceReference);
        self::assertSame('hold:legal-review-1', $plan->holdAndLegalReviewEvidenceReference);
        self::assertSame('audit:retirement-preflight-1', $plan->retirementAuditEvidenceReference);
        self::assertTrue($plan->commonDisposalGovernanceRequired);
        self::assertTrue($plan->actualDestructionVerificationRequired);
        self::assertFalse($plan->destructionPerformed);
    }

    public function test_missing_retention_replacement_dependency_hold_or_legal_fact_blocks_preflight(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->verifiedManifest();
        $replacement = $this->verifiedManifest();

        foreach ([
            ['retentionDeadlineReached' => null],
            ['replacementCoverageVerified' => null],
            ['retainedDependencyChainsRecoverable' => null],
            ['holdCoverage' => PreservationHoldCoverage::Restricted],
            ['holdCoverage' => PreservationHoldCoverage::Indeterminate],
            ['legalRequirementsChecked' => null],
        ] as $overrides) {
            try {
                BackupRecoveryRetirementLifecycle::plan(
                    $operation, $backup, $replacement, $this->evidence($operation, $backup, $replacement, $overrides),
                );
                self::fail('An unresolved backup retirement condition was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery retirement is not eligible for preflight.', $exception->getMessage());
            }
        }
    }

    public function test_backup_pair_must_be_qualified_and_bound_to_same_scope(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->verifiedManifest();
        $replacement = $this->verifiedManifest();

        foreach ([
            [$backup, $this->unverifiedManifest()],
            [$backup, $this->verifiedManifest('scope:other')],
            [$this->unverifiedManifest(), $replacement],
        ] as [$target, $candidate]) {
            try {
                BackupRecoveryRetirementLifecycle::plan(
                    $operation, $target, $candidate, $this->evidence($operation, $target, $candidate),
                );
                self::fail('Unqualified or cross-scope backup retirement preflight was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery retirement is not eligible for preflight.', $exception->getMessage());
            }
        }
    }

    public function test_evidence_cannot_be_reused_for_another_backup_pair_or_malformed_reference(): void
    {
        $operation = CanonicalIdentifier::generate();
        $backup = $this->verifiedManifest();
        $replacement = $this->verifiedManifest();
        $evidence = $this->evidence($operation, $backup, $replacement);
        $otherOperation = CanonicalIdentifier::generate();
        $otherBackup = $this->verifiedManifest();
        $otherReplacement = $this->verifiedManifest();

        foreach ([
            [$otherOperation, $backup, $replacement],
            [$operation, $otherBackup, $replacement],
            [$operation, $backup, $otherReplacement],
        ] as [$attempt, $target, $candidate]) {
            try {
                BackupRecoveryRetirementLifecycle::plan($attempt, $target, $candidate, $evidence);
                self::fail('Retirement evidence was reused for another operation or backup pair.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery retirement is not eligible for preflight.', $exception->getMessage());
            }
        }

        foreach ([
            ['retentionDecisionEvidenceReference' => ''],
            ['dependencyChainEvidenceReference' => "dependency:\nunsafe"],
            ['holdAndLegalReviewEvidenceReference' => "hold:\xFFunsafe"],
            ['retirementAuditEvidenceReference' => 'invalid'],
        ] as $overrides) {
            try {
                BackupRecoveryRetirementLifecycle::plan(
                    $operation, $backup, $replacement,
                    $this->evidence($operation, $backup, $replacement, [], $overrides),
                );
                self::fail('Missing or malformed retirement evidence reference was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery retirement is not eligible for preflight.', $exception->getMessage());
            }
        }
    }

    /**
     * @param  array<string, mixed>  $gateOverrides
     * @param  array<string, string>  $referenceOverrides
     */
    private function evidence(
        CanonicalIdentifier $operation,
        BackupRecoveryManifest $backup,
        BackupRecoveryManifest $replacement,
        array $gateOverrides = [],
        array $referenceOverrides = [],
    ): BackupRecoveryRetirementEvidence {
        $gates = array_replace([
            'retentionDeadlineReached' => true,
            'replacementCoverageVerified' => true,
            'retainedDependencyChainsRecoverable' => true,
            'holdCoverage' => PreservationHoldCoverage::Clear,
            'legalRequirementsChecked' => true,
        ], $gateOverrides);

        return new BackupRecoveryRetirementEvidence(
            $operation,
            $backup->backupId,
            $backup->fingerprint(),
            $replacement->backupId,
            $replacement->fingerprint(),
            $referenceOverrides['retentionDecisionEvidenceReference'] ?? 'retention:decision-1',
            $referenceOverrides['dependencyChainEvidenceReference'] ?? 'dependency:chain-review-1',
            $referenceOverrides['holdAndLegalReviewEvidenceReference'] ?? 'hold:legal-review-1',
            $referenceOverrides['retirementAuditEvidenceReference'] ?? 'audit:retirement-preflight-1',
            $gates['retentionDeadlineReached'],
            $gates['replacementCoverageVerified'],
            $gates['retainedDependencyChainsRecoverable'],
            $gates['holdCoverage'],
            $gates['legalRequirementsChecked'],
        );
    }

    private function verifiedManifest(string $scopeReference = 'scope:application'): BackupRecoveryManifest
    {
        $manifest = $this->unverifiedManifest($scopeReference);

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function unverifiedManifest(string $scopeReference = 'scope:application'): BackupRecoveryManifest
    {
        return new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), $scopeReference, new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1'], 'format:v2', 'key:v2', 'sha256:digest', 'location:registered',
            new DateTimeImmutable('2026-01-02T00:00:00Z'), null, 'hold-evidence:ref',
            new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true),
        );
    }
}
