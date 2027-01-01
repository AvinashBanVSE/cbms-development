<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\BackupRecoveryManifest;
use App\Domain\DataGovernance\BackupRecoveryManifestEvidence;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class BackupRecoveryManifestTest extends TestCase
{
    public function test_manifest_preserves_exact_backup_and_recovery_qualification_references(): void
    {
        $manifest = $this->manifest($this->evidence());

        self::assertSame('scope:application', $manifest->scopeReference);
        self::assertSame('format:v2', $manifest->formatVersion);
        self::assertSame('key-reference:archive:v2', $manifest->keyReference);
        self::assertSame('sha256:manifest-digest', $manifest->integrityDigest);
        self::assertSame('location:registered-provider-object', $manifest->locationReference);
        self::assertSame(['base:1', 'increment:2'], $manifest->dependencyChain);
        self::assertTrue($manifest->isQualified());
    }

    public function test_unresolved_recovery_qualification_never_marks_manifest_qualified(): void
    {
        $fields = [
            'databaseAndObjectMetadataCovered', 'configurationReferencesCovered', 'auditIntegrityCovered',
            'keyRecoveryQualified', 'manifestIntegrityVerified', 'registeredRecoveryCapabilityQualified',
            'holdsAndEvidenceMetadataPreserved',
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
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', []],
            ['scope', 'format:v2', 'key:v2', 'digest', 'location', 'evidence', ['base:1', ' ']]] as [$scope, $format, $key, $digest, $location, $hold, $dependencies]) {
            try {
                new BackupRecoveryManifest(
                    CanonicalIdentifier::generate(), $scope, new DateTimeImmutable('2026-01-01T00:00:00Z'),
                    $dependencies, $format, $key, $digest, $location,
                    new DateTimeImmutable('2026-01-02T00:00:00Z'), $hold, $this->evidence(),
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
            'hold-evidence:ref', $evidence,
        );
    }

    private function evidence(): BackupRecoveryManifestEvidence
    {
        return new BackupRecoveryManifestEvidence(true, true, true, true, true, true, true);
    }
}
