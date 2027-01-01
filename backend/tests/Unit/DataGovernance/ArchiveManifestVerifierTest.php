<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ArchiveManifestVerificationEvidence;
use App\Application\DataGovernance\ArchiveManifestVerifier;
use App\Application\DataGovernance\ArchiveSegmentContentReader;
use App\Application\DataGovernance\ArchiveSegmentVerificationRequest;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveManifestVerifierTest extends TestCase
{
    public function test_manifest_is_verified_only_after_every_exact_segment_is_read_and_checked(): void
    {
        $manifest = $this->manifest();
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new QueueArchiveSegmentContentReader([$this->content($reference, 1, 'archive-data')]);
        $verificationId = CanonicalIdentifier::generate();
        $verified = (new ArchiveManifestVerifier($reader))->verify(
            $manifest,
            [new ArchiveSegmentVerificationRequest('segment:records-1', $this->access($reference))],
            $this->evidence($manifest, $verificationId),
            $verificationId,
            new DateTimeImmutable('2026-01-03T00:00:00Z'),
        );

        self::assertTrue($verified->isVerified());
        self::assertSame(1, $reader->calls);
    }

    public function test_incomplete_source_evidence_or_segment_requests_cannot_verify_manifest(): void
    {
        $manifest = $this->manifest();
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new QueueArchiveSegmentContentReader([$this->content($reference, 1, 'archive-data')]);
        $verifier = new ArchiveManifestVerifier($reader);
        $request = new ArchiveSegmentVerificationRequest('segment:records-1', $this->access($reference));
        $verificationId = CanonicalIdentifier::generate();

        try {
            $verifier->verify(
                $manifest, [$request], $this->evidence($manifest, $verificationId, schemaCompatible: null),
                $verificationId, new DateTimeImmutable('2026-01-03T00:00:00Z'),
            );
            self::fail('Unresolved schema compatibility was treated as verification.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest verification is incomplete.', $exception->getMessage());
        }

        try {
            $verifier->verify(
                $manifest, [$request], $this->evidence($manifest, $verificationId, encryptionAndKeyRecoverable: false),
                $verificationId, new DateTimeImmutable('2026-01-03T00:00:00Z'),
            );
            self::fail('Unavailable encryption/key-recovery evidence was treated as verified.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest verification is incomplete.', $exception->getMessage());
        }

        try {
            $verifier->verify(
                $manifest, [], $this->evidence($manifest, $verificationId),
                $verificationId, new DateTimeImmutable('2026-01-03T00:00:00Z'),
            );
            self::fail('An archive with an unrequested segment was verified.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest verification is incomplete.', $exception->getMessage());
        }
        self::assertSame(0, $reader->calls);
    }

    public function test_manifest_verification_requires_safe_audit_evidence_before_reading_objects(): void
    {
        $manifest = $this->manifest();
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new QueueArchiveSegmentContentReader([$this->content($reference, 1, 'archive-data')]);
        $verifier = new ArchiveManifestVerifier($reader);
        $request = new ArchiveSegmentVerificationRequest('segment:records-1', $this->access($reference));
        $verificationId = CanonicalIdentifier::generate();

        foreach ([null, 'unsafe reference'] as $auditReference) {
            try {
                $verifier->verify(
                    $manifest,
                    [$request],
                    $this->evidence($manifest, $verificationId, mandatoryAuditEvidenceReference: $auditReference),
                    $verificationId,
                    new DateTimeImmutable('2026-01-03T00:00:00Z'),
                );
                self::fail('Archive verification without safe mandatory audit evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive manifest verification is incomplete.', $exception->getMessage());
            }
        }

        self::assertSame(0, $reader->calls);
    }

    public function test_verification_time_cannot_predate_archive_generation(): void
    {
        $manifest = $this->manifest();
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new QueueArchiveSegmentContentReader([
            $this->content($reference, 1, 'archive-data'),
        ]);
        $verificationId = CanonicalIdentifier::generate();
        try {
            (new ArchiveManifestVerifier($reader))->verify(
                $manifest,
                [new ArchiveSegmentVerificationRequest('segment:records-1', $this->access($reference))],
                $this->evidence($manifest, $verificationId),
                $verificationId,
                new DateTimeImmutable('2026-01-01T00:00:00Z'),
            );
            self::fail('Verification was recorded before archive generation.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest verification is incomplete.', $exception->getMessage());
        }
        self::assertSame(0, $reader->calls);
    }

    public function test_non_verification_storage_purpose_is_rejected_before_any_segment_read(): void
    {
        $manifest = $this->manifest();
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new QueueArchiveSegmentContentReader([$this->content($reference, 1, 'archive-data')]);
        $request = new ArchiveSegmentVerificationRequest(
            'segment:records-1',
            new ObjectStorageAccessRequest(
                $reference, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'archive_read',
            ),
        );
        $verificationId = CanonicalIdentifier::generate();

        try {
            (new ArchiveManifestVerifier($reader))->verify(
                $manifest, [$request], $this->evidence($manifest, $verificationId),
                $verificationId, new DateTimeImmutable('2026-01-03T00:00:00Z'),
            );
            self::fail('Archive verification proceeded under a non-verification storage purpose.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest verification requests are unavailable.', $exception->getMessage());
        }

        self::assertSame(0, $reader->calls);
    }

    public function test_verification_evidence_is_bound_to_exact_manifest_and_operation(): void
    {
        $manifest = $this->manifest();
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new QueueArchiveSegmentContentReader([$this->content($reference, 1, 'archive-data')]);
        $verificationId = CanonicalIdentifier::generate();
        $evidence = $this->evidence($manifest, $verificationId);

        try {
            (new ArchiveManifestVerifier($reader))->verify(
                $manifest,
                [new ArchiveSegmentVerificationRequest('segment:records-1', $this->access($reference))],
                $evidence,
                CanonicalIdentifier::generate(),
                new DateTimeImmutable('2026-01-03T00:00:00Z'),
            );
            self::fail('Evidence for another archive verification operation was reused.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest verification is incomplete.', $exception->getMessage());
        }

        self::assertSame(0, $reader->calls);
    }

    public function test_wrong_exact_object_or_wrong_bytes_fail_and_close_read_stream(): void
    {
        $manifest = $this->manifest();
        $object = ObjectStorageReference::fromStrings('archive', 'object-1');
        $verificationId = CanonicalIdentifier::generate();
        $reader = new QueueArchiveSegmentContentReader([
            $this->content(ObjectStorageReference::fromStrings('archive', 'other-object'), 1, 'archive-data'),
        ]);
        try {
            (new ArchiveManifestVerifier($reader))->verify(
                $manifest, [new ArchiveSegmentVerificationRequest('segment:records-1', $this->access($object))],
                $this->evidence($manifest, $verificationId), $verificationId,
                new DateTimeImmutable('2026-01-03T00:00:00Z'),
            );
            self::fail('A different returned storage reference passed manifest verification.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest object verification failed.', $exception->getMessage());
        }
        self::assertFalse(is_resource($reader->lastContent?->stream));

        $mismatch = new QueueArchiveSegmentContentReader([$this->content($object, 1, 'altered-data')]);
        try {
            $verificationId = CanonicalIdentifier::generate();
            (new ArchiveManifestVerifier($mismatch))->verify(
                $manifest, [new ArchiveSegmentVerificationRequest('segment:records-1', $this->access($object))],
                $this->evidence($manifest, $verificationId), $verificationId,
                new DateTimeImmutable('2026-01-03T00:00:00Z'),
            );
            self::fail('Mismatched object content passed manifest verification.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest object verification failed.', $exception->getMessage());
        }
        self::assertFalse(is_resource($mismatch->lastContent?->stream));

        $reportedMatch = new QueueArchiveSegmentContentReader([
            $this->content($object, 1, 'altered-data', hash('sha256', 'archive-data')),
        ]);
        try {
            $verificationId = CanonicalIdentifier::generate();
            (new ArchiveManifestVerifier($reportedMatch))->verify(
                $manifest, [new ArchiveSegmentVerificationRequest('segment:records-1', $this->access($object))],
                $this->evidence($manifest, $verificationId), $verificationId,
                new DateTimeImmutable('2026-01-03T00:00:00Z'),
            );
            self::fail('Altered bytes with matching reported digest passed manifest verification.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest object verification failed.', $exception->getMessage());
        }
        self::assertFalse(is_resource($reportedMatch->lastContent?->stream));
    }

    private function manifest(): ArchiveManifest
    {
        return new ArchiveManifest(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'business', 'organization',
            new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z'),
            'json_v1', 'adapter_v1', 'key:archive:v1',
            [new ArchiveManifestSegment(
                'segment:records-1', ObjectStorageReference::fromStrings('archive', 'object-1'), 1,
                'business_records', 'schema_v1', 2, strlen('archive-data'), hash('sha256', 'archive-data'),
                ObjectStorageLogicalReference::fromStrings('business', 'records-1'),
            )],
        );
    }

    private function access(ObjectStorageReference $reference): ObjectStorageAccessRequest
    {
        return new ObjectStorageAccessRequest(
            $reference, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'archive_verify',
        );
    }

    private function evidence(
        ArchiveManifest $manifest,
        CanonicalIdentifier $verificationId,
        ?bool $sourceInventoryComplete = true,
        ?bool $encryptionAndKeyRecoverable = true,
        ?bool $schemaCompatible = true,
        ?bool $dependenciesResolved = true,
        ?string $mandatoryAuditEvidenceReference = 'audit:archive-verification-1',
    ): ArchiveManifestVerificationEvidence {
        return new ArchiveManifestVerificationEvidence(
            $verificationId, $manifest->archiveId, $manifest->fingerprint(),
            $sourceInventoryComplete, $encryptionAndKeyRecoverable, $schemaCompatible, $dependenciesResolved,
            $mandatoryAuditEvidenceReference,
        );
    }

    private function content(
        ObjectStorageReference $reference,
        int $version,
        string $payload,
        ?string $reportedDigest = null,
    ): ObjectStorageRetrievedContent {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $payload);
        rewind($stream);

        return new ObjectStorageRetrievedContent(
            $stream, $reference, $version, 'version:'.$version, strlen($payload),
            $reportedDigest ?? hash('sha256', $payload),
        );
    }
}

final class QueueArchiveSegmentContentReader implements ArchiveSegmentContentReader
{
    public int $calls = 0;

    /** @var list<ObjectStorageRetrievedContent> */
    private array $content;

    public ?ObjectStorageRetrievedContent $lastContent = null;

    /** @param list<ObjectStorageRetrievedContent> $content */
    public function __construct(array $content)
    {
        $this->content = $content;
    }

    public function read(ObjectStorageAccessRequest $request, string $reason): ObjectStorageRetrievedContent
    {
        $this->calls++;
        $content = array_shift($this->content)
            ?? throw new InvalidArgumentException('Test archive content unavailable.');
        $this->lastContent = $content;

        return $content;
    }
}
