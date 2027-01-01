<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ArchiveSegmentContentReader;
use App\Application\DataGovernance\CustomerExportDownloadEvidence;
use App\Application\DataGovernance\VerifiedCustomerExportFileRetrieval;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportManifestVerification;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VerifiedCustomerExportFileRetrievalTest extends TestCase
{
    public function test_download_rechecks_authority_and_returns_only_exact_manifest_file_version(): void
    {
        $manifest = $this->manifest([]);
        $file = $manifest->files[0];
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $content = (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
            $manifest,
            $file->fileId,
            $this->access($reference),
            $this->evidence(),
        );

        self::assertSame($reference, $content->reference);
        self::assertSame($file->objectVersion, $content->version);
        self::assertTrue($reader->wasRead);
        fclose($content->stream);
    }

    public function test_incomplete_manifest_unresolved_authority_or_wrong_object_is_never_read(): void
    {
        $file = $this->manifest([])->files[0];
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $retrieval = new VerifiedCustomerExportFileRetrieval($reader);

        foreach ([[$this->manifest(['record:failed']), $this->evidence(), $reference],
            [$this->manifest([]), new CustomerExportDownloadEvidence(null, true, true, true, true), $reference],
            [$this->manifest([]), $this->evidence(), ObjectStorageReference::fromStrings('exports', 'other-object')]] as [$manifest, $evidence, $reference]) {
            try {
                $retrieval->retrieve($manifest, $file->fileId, $this->access($reference), $evidence);
                self::fail('Unauthorized or incomplete export file was retrieved.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export download is unavailable.', $exception->getMessage());
            }
        }

        self::assertFalse($reader->wasRead);
    }

    public function test_content_version_length_and_checksum_mismatch_closes_stream(): void
    {
        $manifest = $this->manifest([]);
        $file = $manifest->files[0];
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion + 1,
            $file->contentLength, $file->sha256);

        try {
            (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
                $manifest, $file->fileId, $this->access($reference), $this->evidence(),
            );
            self::fail('Mismatched export object version was returned.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export file integrity mismatch.', $exception->getMessage());
        }

        self::assertTrue($reader->wasRead);
        self::assertFalse(is_resource($reader->lastStream));
    }

    private function manifest(array $missing): CustomerExportManifest
    {
        $manifest = new CustomerExportManifest(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'organization',
            'organization:customer-1', 'json_v1', ['business.records'], ['business.records' => 1],
            [], $missing, new DateTimeImmutable('2026-02-01T00:00:00Z'),
            new DateTimeImmutable('2026-02-02T00:00:00Z'), [new CustomerExportFile(
                'file:export-1', ObjectStorageReference::fromStrings('exports', 'internal-object'), 3, 2048,
                hash('sha256', 'export-file'), 'source:business-record-collection',
            )], ['source:business-record-collection'],
        );

        return $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-02-03T00:00:00Z'), true,
        ));
    }

    private function evidence(): CustomerExportDownloadEvidence
    {
        return new CustomerExportDownloadEvidence(true, true, true, true, true);
    }

    private function access(ObjectStorageReference $reference): ObjectStorageAccessRequest
    {
        return new ObjectStorageAccessRequest(
            $reference, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'customer_export',
        );
    }
}

final class FakeCustomerExportContentReader implements ArchiveSegmentContentReader
{
    public bool $wasRead = false;

    /** @var resource|false|null */
    public mixed $lastStream = null;

    public function __construct(
        private ObjectStorageReference $reference,
        private int $version,
        private int $length,
        private string $sha256,
    ) {}

    public function read(ObjectStorageAccessRequest $request, string $reason): ObjectStorageRetrievedContent
    {
        $this->wasRead = true;
        $this->lastStream = fopen('php://memory', 'r+');

        return new ObjectStorageRetrievedContent(
            $this->lastStream,
            $this->reference,
            $this->version,
            'version:'.$this->version,
            $this->length,
            $this->sha256,
        );
    }
}
