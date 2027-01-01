<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Domain\DataGovernance\BackupRecoveryManifestVerification;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryManifestTest extends TestCase
{
    public function test_manifest_preserves_exact_backup_and_recovery_qualification_references(): void
    {
        $manifest = $this->verifiedManifest();

        self::assertSame('scope:application', $manifest->scopeReference);
        self::assertSame('format:v2', $manifest->formatVersion);
        self::assertSame('key-reference:archive:v2', $manifest->keyReference);
        self::assertSame('sha256:manifest-digest', $manifest->integrityDigest);
        self::assertSame('location:registered-provider-object', $manifest->locationReference);
        self::assertEquals(new DateTimeImmutable('2027-01-02T00:00:00Z'), $manifest->expiresAt);
        self::assertSame(['base:1', 'increment:2'], $manifest->dependencyChain);
        self::assertTrue($manifest->isQualified());
    }

    public function test_qualification_must_bind_to_exact_manifest_fingerprint(): void
    {
        $manifest = $this->manifest($this->evidence());
        $verification = new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        );
        self::assertTrue($manifest->withVerification($verification)->isQualified());

        $changed = new BackupRecoveryManifest(
            $manifest->backupId, $manifest->scopeReference, $manifest->cutoff, $manifest->dependencyChain,
            $manifest->formatVersion, $manifest->keyReference, 'sha256:changed', $manifest->locationReference,
            $manifest->createdAt, $manifest->expiresAt, $manifest->holdAndEvidenceReference, $manifest->evidence,
        );
        self::assertNotSame($manifest->fingerprint(), $changed->fingerprint());
        self::assertFalse($changed->isQualified());
    }

    public function test_verification_cannot_be_reused_after_qualification_evidence_changes(): void
    {
        $manifest = $this->manifest($this->evidence());
        $verification = new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        );
        $changedEvidence = new BackupRecoveryManifestEvidence(
            true, true, true, true, true, true, true, true, true, true, true, false,
        );
        $changed = new BackupRecoveryManifest(
            $manifest->backupId, $manifest->scopeReference, $manifest->cutoff, $manifest->dependencyChain,
            $manifest->formatVersion, $manifest->keyReference, $manifest->integrityDigest, $manifest->locationReference,
            $manifest->createdAt, $manifest->expiresAt, $manifest->holdAndEvidenceReference, $changedEvidence,
        );

        self::assertNotSame($manifest->fingerprint(), $changed->fingerprint());
        try {
            $changed->withVerification($verification);
            self::fail('Verification was reused after backup qualification evidence changed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery manifest verification did not pass.', $exception->getMessage());
        }
    }

    public function test_creation_time_cannot_precede_the_recovery_cutoff(): void
    {
        try {
            new BackupRecoveryManifest(
                CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-02T00:00:00Z'),
                ['base:1'], 'format:v2', 'key:v2', 'digest', 'location',
                new DateTimeImmutable('2026-01-01T00:00:00Z'), null, 'evidence', $this->evidence(),
            );
            self::fail('Backup manifest created before its recovery cutoff was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery manifest identity is incomplete.', $exception->getMessage());
        }
    }

    public function test_expiry_cannot_precede_backup_creation(): void
    {
        try {
            new BackupRecoveryManifest(
                CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
                ['base:1'], 'format:v2', 'key:v2', 'digest', 'location',
                new DateTimeImmutable('2026-01-02T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z'),
                'evidence', $this->evidence(),
            );
            self::fail('Backup expiry at creation time was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Backup recovery manifest identity is incomplete.', $exception->getMessage());
        }
    }

    public function test_unresolved_recovery_qualification_never_marks_manifest_qualified(): void
    {
        $fields = [
            'databaseAndObjectMetadataCovered', 'configurationReferencesCovered', 'auditIntegrityCovered',
            'keyRecoveryQualified', 'manifestIntegrityVerified', 'registeredRecoveryCapabilityQualified',
            'holdsAndEvidenceMetadataPreserved', 'expiryAndHoldRulesResolved', 'independentFailureDomainQualified',
            'separateAdministrativeBoundaryQualified', 'approvedRecoveryRegionQualified',
            'consistentCutoffAndDependencyChainVerified',
        ];
        foreach ($fields as $failed) {
            $values = array_fill_keys($fields, true);
            $values[$failed] = null;
            self::assertFalse($this->manifest(new BackupRecoveryManifestEvidence(...array_values($values)))->isQualified());
        }
    }

    public function test_manifest_rejects_missing_identity_or_dependency_references(): void
    {
        foreach ([['', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', ['base:1']],
            ['scope:application', 'format:v2', 'key:v2', 'sha256:manifest-digest', 'https://storage.example/object?token=secret', 'evidence:backup', ['base:1']],
            ['scope:application', 'format:v2', 'key:v2', 'sha256:manifest-digest', 'location:object', 'evidence:backup', ['https://storage.example/increment?token=secret']],
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', []],
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', ['base:1', ' ']],
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', ['base:1', 'base:1']],
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', ['base:1', 2]],
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', ['base:1' => 'increment:2']],
            ["scope:\napplication", 'format:v2', 'key:v2', 'digest', 'location', 'evidence', ['base:1']],
            ['scope', 'format:v2', "key:\0v2", 'digest', 'location', 'evidence', ['base:1']],
            ['scope', 'format:v2', 'key:v2', "digest:\xFF", 'location', 'evidence', ['base:1']],
            ['scope', 'format:v2', 'key:v2', 'digest', "location:\x7F", 'evidence', ['base:1']],
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', "evidence:\nref", ['base:1']],
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', ["base:\n1"]]] as [$scope, $format, $key, $digest, $location, $hold, $dependencies]) {
            try {
                new BackupRecoveryManifest(
                    CanonicalIdentifier::generate(), $scope, new DateTimeImmutable('2026-01-01T00:00:00Z'),
                    $dependencies, $format, $key, $digest, $location,
                    new DateTimeImmutable('2026-01-02T00:00:00Z'), null, $hold, $this->evidence(),
                );
                self::fail('Incomplete backup recovery identity was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Backup recovery manifest identity is incomplete.', $exception->getMessage());
            }
        }
    }

    private function manifest(BackupRecoveryManifestEvidence $evidence): BackupRecoveryManifest
    {
        return new BackupRecoveryManifest(
            CanonicalIdentifier::generate(), 'scope:application', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['base:1', 'increment:2'], 'format:v2', 'key-reference:archive:v2', 'sha256:manifest-digest',
            'location:registered-provider-object', new DateTimeImmutable('2026-01-02T00:00:00Z'),
            new DateTimeImmutable('2027-01-02T00:00:00Z'), 'hold-evidence:ref', $evidence,
        );
    }

    private function verifiedManifest(): BackupRecoveryManifest
    {
        $manifest = $this->manifest($this->evidence());

        return $manifest->withVerification(new BackupRecoveryManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'), true,
        ));
    }

    private function evidence(): BackupRecoveryManifestEvidence
    {
        return new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true, true, true, true, true, true);
    }
}
