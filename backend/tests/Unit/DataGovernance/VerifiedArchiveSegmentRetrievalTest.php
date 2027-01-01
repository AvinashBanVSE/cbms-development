<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ArchiveSegmentContentReader;
use App\Application\DataGovernance\VerifiedArchiveSegmentRetrieval;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VerifiedArchiveSegmentRetrievalTest extends TestCase
{
    public function test_verified_segment_is_returned_only_after_exact_object_version_length_and_digest_match(): void
    {
        $manifest = $this->verifiedManifest();
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new FakeArchiveSegmentContentReader($this->content($reference, 1, 'archive-data'));
        $content = (new VerifiedArchiveSegmentRetrieval($reader))->retrieve(
            $manifest, 'segment:records-1', $this->access($reference), 'authorized archive read',
        );

        self::assertSame(1, $reader->calls);
        self::assertSame(hash('sha256', 'archive-data'), $content->sha256);
        self::assertSame('archive-data', stream_get_contents($content->stream));
        fclose($content->stream);
    }

    public function test_unverified_manifest_and_wrong_scoped_reference_are_rejected_before_read(): void
    {
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new FakeArchiveSegmentContentReader($this->content($reference, 1, 'archive-data'));
        $retrieval = new VerifiedArchiveSegmentRetrieval($reader);
        $manifest = $this->manifest();

        try {
            $retrieval->retrieve($manifest, 'segment:records-1', $this->access($reference), 'reason');
            self::fail('An unverified archive was retrieved.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Verified archive retrieval is unavailable.', $exception->getMessage());
        }

        $verified = $this->verifiedManifest();
        try {
            $retrieval->retrieve(
                $verified, 'segment:records-1', $this->access(ObjectStorageReference::fromStrings('archive', 'other-object')), 'reason',
            );
            self::fail('An unrelated object reference was retrieved.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Verified archive retrieval is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, $reader->calls);
    }

    public function test_non_archive_storage_purpose_is_rejected_before_read(): void
    {
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new FakeArchiveSegmentContentReader($this->content($reference, 1, 'archive-data'));

        try {
            (new VerifiedArchiveSegmentRetrieval($reader))->retrieve(
                $this->verifiedManifest(),
                'segment:records-1',
                new ObjectStorageAccessRequest(
                    $reference,
                    CanonicalIdentifier::generate(),
                    CanonicalIdentifier::generate(),
                    'customer_export',
                ),
                'reason',
            );
            self::fail('Archive content was retrieved under a non-archive purpose.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Verified archive retrieval is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, $reader->calls);
    }

    public function test_wrong_version_or_content_integrity_closes_stream_and_rejects_disclosure(): void
    {
        $manifest = $this->verifiedManifest();
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        foreach ([
            $this->content($reference, 2, 'archive-data'),
            $this->content($reference, 1, 'altered-data'),
            $this->content($reference, 1, 'altered-data', hash('sha256', 'archive-data')),
        ] as $invalidContent) {
            $reader = new FakeArchiveSegmentContentReader($invalidContent);
            try {
                (new VerifiedArchiveSegmentRetrieval($reader))->retrieve(
                    $manifest, 'segment:records-1', $this->access($reference), 'reason',
                );
                self::fail('Mismatched archive segment content was returned.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Verified archive segment integrity mismatch.', $exception->getMessage());
            }
            self::assertFalse(is_resource($invalidContent->stream));
        }
    }

    public function test_missing_segment_is_rejected_without_storage_access(): void
    {
        $reference = ObjectStorageReference::fromStrings('archive', 'object-1');
        $reader = new FakeArchiveSegmentContentReader($this->content($reference, 1, 'archive-data'));
        try {
            (new VerifiedArchiveSegmentRetrieval($reader))->retrieve(
                $this->verifiedManifest(), 'segment:missing', $this->access($reference), 'reason',
            );
            self::fail('Missing manifest segment was retrieved.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive manifest segment unavailable.', $exception->getMessage());
        }
        self::assertSame(0, $reader->calls);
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

    private function verifiedManifest(): ArchiveManifest
    {
        $manifest = $this->manifest();

        return $manifest->withVerification(new ArchiveManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'),
            true, true, true, true, true, true, 'audit:archive-verification-1',
        ));
    }

    private function access(ObjectStorageReference $reference): ObjectStorageAccessRequest
    {
        return new ObjectStorageAccessRequest(
            $reference, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'archive_read',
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
            $stream,
            $reference,
            $version,
            'version:'.$version,
            strlen($payload),
            $reportedDigest ?? hash('sha256', $payload),
        );
    }
}

final class FakeArchiveSegmentContentReader implements ArchiveSegmentContentReader
{
    public int $calls = 0;

    public function __construct(private readonly ObjectStorageRetrievedContent $content) {}

    public function read(ObjectStorageAccessRequest $request, string $reason): ObjectStorageRetrievedContent
    {
        $this->calls++;

        return $this->content;
    }
}
