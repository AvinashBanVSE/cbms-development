<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveManifestTest extends TestCase
{
    public function test_manifest_is_not_verified_by_object_inventory_alone_and_verification_is_bound_to_its_fingerprint(): void
    {
        $manifest = $this->manifest();
        self::assertFalse($manifest->isVerified());

        $verified = $manifest->withVerification($this->verification($manifest->fingerprint()));

        self::assertTrue($verified->isVerified());
        self::assertNotSame($manifest, $verified);
        self::assertNull($manifest->verification);
    }

    public function test_incomplete_verification_cannot_mark_archive_verified(): void
    {
        $manifest = $this->manifest();
        $verification = new ArchiveManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable,
            true, true, true, true, true, false, 'audit:archive-verification-1',
        );

        try {
            $manifest->withVerification($verification);
            self::fail('An archive without a retrieval check was marked verified.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest verification did not pass.', $exception->getMessage());
        }
        self::assertFalse($manifest->isVerified());
    }

    public function test_verification_requires_a_safe_mandatory_audit_reference(): void
    {
        try {
            new ArchiveManifestVerification(
                CanonicalIdentifier::generate(), hash('sha256', 'manifest'), new DateTimeImmutable,
                true, true, true, true, true, true, 'unsafe reference',
            );
            self::fail('Archive verification with an unsafe audit reference was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive verification evidence unavailable.', $exception->getMessage());
        }
    }

    public function test_verification_for_a_different_or_changed_manifest_is_rejected(): void
    {
        $manifest = $this->manifest();
        $other = $this->manifest('business:other');
        $verification = $this->verification($manifest->fingerprint());

        try {
            $other->withVerification($verification);
            self::fail('Verification evidence for another manifest was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest verification did not pass.', $exception->getMessage());
        }
    }

    public function test_manifest_requires_unique_segment_identity_and_valid_digest(): void
    {
        $segment = $this->segment();
        try {
            new ArchiveManifest(
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'business', 'organization',
                new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z'),
                'json_v1', 'adapter_v1', 'key:archive:v1',
                [$segment, $segment],
            );
            self::fail('Duplicate archive segment identity was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest segment inventory unavailable.', $exception->getMessage());
        }

        try {
            new ArchiveManifestSegment(
                'segment:invalid', ObjectStorageReference::fromStrings('archive', 'object-1'), 1,
                'business_records', 'v1', 1, 4, 'not-a-digest',
                ObjectStorageLogicalReference::fromStrings('archive', 'segment:invalid'),
            );
            self::fail('An invalid segment digest was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest segment unavailable.', $exception->getMessage());
        }

        try {
            new ArchiveManifestSegment(
                'segment:invalid-version', ObjectStorageReference::fromStrings('archive', 'object-2'), 0,
                'business_records', 'v1', 1, 4, hash('sha256', 'valid'),
                ObjectStorageLogicalReference::fromStrings('business', 'records-1'),
            );
            self::fail('A nonpositive archived object version was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest segment unavailable.', $exception->getMessage());
        }
    }

    public function test_archive_and_job_identities_must_be_distinct(): void
    {
        $archiveId = CanonicalIdentifier::generate();
        try {
            new ArchiveManifest(
                $archiveId, $archiveId, 'business', 'organization',
                new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z'),
                'json_v1', 'adapter_v1', 'key:archive:v1',
                [$this->segment()],
            );
            self::fail('Archive and job identity were conflated.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest unavailable.', $exception->getMessage());
        }
    }

    public function test_generation_cannot_precede_the_declared_source_cutoff(): void
    {
        try {
            new ArchiveManifest(
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'business', 'organization',
                new DateTimeImmutable('2026-01-02T00:00:00Z'), new DateTimeImmutable('2026-01-01T00:00:00Z'),
                'json_v1', 'adapter_v1', 'key:archive:v1', [$this->segment()],
            );
            self::fail('An archive was generated before its source cutoff.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest unavailable.', $exception->getMessage());
        }
    }

    public function test_preservation_references_are_validated_and_deduplicated(): void
    {
        try {
            new ArchiveManifest(
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'business', 'organization',
                new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z'),
                'json_v1', 'adapter_v1', 'key:archive:v1',
                [$this->segment()], ['hold:hold-1', 'hold:hold-1'],
            );
            self::fail('Duplicate preservation reference was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest preservation reference unavailable.', $exception->getMessage());
        }
    }

    public function test_manifest_and_dependency_inventories_require_canonical_lists(): void
    {
        $segment = $this->segment();
        $base = [
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'business', 'organization',
            new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z'),
            'json_v1', 'adapter_v1', 'key:archive:v1',
        ];

        foreach ([
            [...$base, ['segment' => $segment], []],
            [...$base, [$segment], ['hold' => 'hold:hold-1']],
        ] as $arguments) {
            try {
                new ArchiveManifest(...$arguments);
                self::fail('An associative archive inventory was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive manifest unavailable.', $exception->getMessage());
            }
        }

        try {
            new ArchiveManifestSegment(
                'segment:dependencies', ObjectStorageReference::fromStrings('archive', 'object-1'), 1,
                'business_records', 'schema_v1', 1, 4, hash('sha256', 'archive-data'),
                ObjectStorageLogicalReference::fromStrings('business', 'records-1'),
                ['dependency' => 'source:record-set-1'],
            );
            self::fail('An associative dependency inventory was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest dependency unavailable.', $exception->getMessage());
        }
    }

    private function manifest(string $logicalId = 'business:records-1'): ArchiveManifest
    {
        [$scope, $stableId] = explode(':', $logicalId, 2);

        return new ArchiveManifest(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            'business',
            'organization',
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            new DateTimeImmutable('2026-01-02T00:00:00Z'),
            'json_v1',
            'adapter_v1',
            'key:archive:v1',
            [new ArchiveManifestSegment(
                'segment:records-1',
                ObjectStorageReference::fromStrings('archive', 'object-1'),
                1,
                'business_records',
                'schema_v1',
                2,
                12,
                hash('sha256', 'archive-data'),
                ObjectStorageLogicalReference::fromStrings($scope, $stableId),
                ['source:record-set-1'],
            )],
            ['hold:hold-1'],
        );
    }

    private function segment(): ArchiveManifestSegment
    {
        return new ArchiveManifestSegment(
            'segment:records-1', ObjectStorageReference::fromStrings('archive', 'object-1'), 1,
            'business_records', 'schema_v1', 2, 12,
            hash('sha256', 'archive-data'),
            ObjectStorageLogicalReference::fromStrings('business', 'records-1'),
        );
    }

    private function verification(string $fingerprint): ArchiveManifestVerification
    {
        return new ArchiveManifestVerification(
            CanonicalIdentifier::generate(), $fingerprint, new DateTimeImmutable('2026-01-02T00:00:00Z'),
            true, true, true, true, true, true, 'audit:archive-verification-1',
        );
    }
}
