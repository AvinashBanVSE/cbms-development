<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ArchiveSegmentContentReader;
use App\Application\DataGovernance\CustomerExportDownloadEvidence;
use App\Application\DataGovernance\VerifiedCustomerExportDownloadResult;
use App\Application\DataGovernance\VerifiedCustomerExportFileRetrieval;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Domain\DataGovernance\CustomerExportAvailabilityWindow;
use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportManifestVerification;
use App\Domain\DataGovernance\CustomerExportRequestLifecycle;
use App\Domain\DataGovernance\CustomerExportRequestPlan;
use App\Domain\DataGovernance\OffboardingDownloadWindow;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class VerifiedCustomerExportFileRetrievalTest extends TestCase
{
    public function test_download_rechecks_authority_and_returns_only_exact_manifest_file_version(): void
    {
        $manifest = $this->manifest([]);
        $file = $this->file($manifest);
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $access = $this->access($reference);
        $evidence = $this->evidence($manifest, $access);
        $result = (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
            $manifest,
            $this->availability($manifest),
            new DateTimeImmutable('2026-02-04T00:00:00Z'),
            $this->request($manifest),
            $file->fileId,
            $access,
            $evidence->downloadOperationId,
            $evidence,
        );

        self::assertInstanceOf(VerifiedCustomerExportDownloadResult::class, $result);
        self::assertSame($evidence, $result->evidence);
        self::assertSame('audit:export-download-1', $result->evidence->auditEvidenceReference);
        $content = $result->content;
        self::assertSame($reference, $content->reference);
        self::assertSame($file->objectVersion, $content->version);
        self::assertTrue($reader->wasRead);
        fclose($content->stream);
    }

    public function test_incomplete_manifest_unresolved_authority_or_wrong_object_is_never_read(): void
    {
        $file = $this->file($this->manifest([]));
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $retrieval = new VerifiedCustomerExportFileRetrieval($reader);

        $incomplete = $this->manifest(['record:failed']);
        $incompleteAccess = $this->access($reference);
        try {
            $this->availability($incomplete);
            self::fail('An incomplete export created a file download availability window.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export availability is not eligible.', $exception->getMessage());
        }
        $unauthorizedManifest = $this->manifest([]);
        $wrongObjectManifest = $this->manifest([]);
        $wrongPackageManifest = $this->manifest([]);
        $wrongObject = ObjectStorageReference::fromStrings('exports', 'other-object');
        $wrongObjectAccess = $this->access($wrongObject);
        foreach ([[$unauthorizedManifest, $this->evidence($unauthorizedManifest, $incompleteAccess, null), $incompleteAccess],
            [$wrongObjectManifest, $this->evidence($wrongObjectManifest, $wrongObjectAccess), $wrongObjectAccess],
            [$wrongPackageManifest, $this->evidence($unauthorizedManifest, $incompleteAccess), $incompleteAccess]] as [$manifest, $evidence, $access]) {
            try {
                $retrieval->retrieve(
                    $manifest, $this->availability($manifest), new DateTimeImmutable('2026-02-04T00:00:00Z'),
                    $this->request($manifest), $file->fileId, $access, $evidence->downloadOperationId, $evidence,
                );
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
        $file = $this->file($manifest);
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion + 1,
            $file->contentLength, $file->sha256);
        $access = $this->access($reference);

        try {
            (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
                $manifest, $this->availability($manifest), new DateTimeImmutable('2026-02-04T00:00:00Z'),
                $this->request($manifest), $file->fileId, $access,
                ($evidence = $this->evidence($manifest, $access))->downloadOperationId, $evidence,
            );
            self::fail('Mismatched export object version was returned.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export file integrity mismatch.', $exception->getMessage());
        }

        self::assertTrue($reader->wasRead);
        self::assertFalse(is_resource($reader->lastStream));
    }

    public function test_altered_file_bytes_with_matching_reported_digest_are_rejected(): void
    {
        $manifest = $this->manifest([]);
        $file = $this->file($manifest);
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader(
            $reference, $file->objectVersion, $file->contentLength, $file->sha256, 'alteredfile',
        );
        $access = $this->access($reference);

        try {
            (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
                $manifest, $this->availability($manifest), new DateTimeImmutable('2026-02-04T00:00:00Z'),
                $this->request($manifest), $file->fileId, $access,
                ($evidence = $this->evidence($manifest, $access))->downloadOperationId, $evidence,
            );
            self::fail('Altered export bytes with matching reported digest were disclosed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export file integrity mismatch.', $exception->getMessage());
        }

        self::assertFalse(is_resource($reader->lastStream));
    }

    public function test_download_rejects_manifest_for_a_different_original_request_before_read(): void
    {
        $manifest = $this->manifest([]);
        $file = $this->file($manifest);
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $access = $this->access($reference);
        $request = new CustomerExportRequestPlan(
            $manifest->operationId, $manifest->authorizedContext, $manifest->scopeReference,
            $manifest->schemaVersion, ['account.identity'], $manifest->sourceCutoff,
            CustomerExportRequestLifecycle::selectionFingerprint(
                $manifest->authorizedContext, $manifest->scopeReference, $manifest->schemaVersion,
                ['account.identity'], $manifest->sourceCutoff,
            ),
            'export_authority:proof-1',
            'audit:export-request-1',
        );

        try {
            (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
                $manifest, $this->availability($manifest), new DateTimeImmutable('2026-02-04T00:00:00Z'),
                $request, $file->fileId, $access,
                ($evidence = $this->evidence($manifest, $access))->downloadOperationId, $evidence,
            );
            self::fail('Export generated for a different request was retrieved.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export download is unavailable.', $exception->getMessage());
        }

        self::assertFalse($reader->wasRead);
    }

    public function test_download_rejects_storage_access_for_a_different_purpose_before_read(): void
    {
        $manifest = $this->manifest([]);
        $file = $this->file($manifest);
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $access = $this->access($reference, 'archive_restore');
        $evidence = $this->evidence($manifest, $access);
        self::assertFalse($evidence->passesFor($manifest, $file, $access, $evidence->downloadOperationId));

        try {
            (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
                $manifest, $this->availability($manifest), new DateTimeImmutable('2026-02-04T00:00:00Z'),
                $this->request($manifest), $file->fileId, $access,
                $evidence->downloadOperationId, $evidence,
            );
            self::fail('Customer export content was retrieved for a different purpose.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export download is unavailable.', $exception->getMessage());
        }

        self::assertFalse($reader->wasRead);
    }

    public function test_download_requires_exact_operation_and_mandatory_audit_evidence(): void
    {
        $manifest = $this->manifest([]);
        $file = $this->file($manifest);
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $retrieval = new VerifiedCustomerExportFileRetrieval($reader);
        $access = $this->access($reference);
        $requestedAt = new DateTimeImmutable('2026-02-04T00:00:00Z');
        $request = $this->request($manifest);

        foreach ([
            $this->evidence($manifest, $access, auditEvidenceReference: null),
            $this->evidence($manifest, $access, auditEvidenceReference: 'unsafe audit reference'),
        ] as $evidence) {
            try {
                $retrieval->retrieve(
                    $manifest, $this->availability($manifest), $requestedAt, $request,
                    $file->fileId, $access, $evidence->downloadOperationId, $evidence,
                );
                self::fail('Download without safe mandatory audit evidence was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Customer export download is unavailable.', $exception->getMessage());
            }
        }

        $evidence = $this->evidence($manifest, $access);
        try {
            $retrieval->retrieve(
                $manifest, $this->availability($manifest), $requestedAt, $request,
                $file->fileId, $access, CanonicalIdentifier::generate(), $evidence,
            );
            self::fail('Download evidence for another operation was reused.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export download is unavailable.', $exception->getMessage());
        }

        self::assertFalse($reader->wasRead);
    }

    public function test_download_evidence_cannot_be_reused_for_another_file_in_the_same_package(): void
    {
        $original = $this->manifest([]);
        $firstFile = $this->file($original);
        $secondFile = new CustomerExportFile(
            'file:export-2',
            ObjectStorageReference::fromStrings('exports', 'second-object'),
            5,
            1024,
            hash('sha256', 'second-export-file'),
            'source:another-business-record-collection',
            true,
            'key-reference:secret',
        );
        $manifest = new CustomerExportManifest(
            $original->packageId,
            $original->operationId,
            $original->requestSelectionFingerprint,
            $original->authorizedContext,
            $original->scopeReference,
            $original->schemaVersion,
            $original->selectedTypeIds,
            $original->includedCounts,
            $original->intentionallyOmittedReferences,
            $original->missingOrFailedReferences,
            $original->sourceCutoff,
            $original->generatedAt,
            [$firstFile, $secondFile],
            $original->provenanceReferences,
        );
        $manifest = $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-02-03T00:00:00Z'), true,
        ));
        $reader = new FakeCustomerExportContentReader(
            $secondFile->objectReferenceForAuthorizedRetrieval(),
            $secondFile->objectVersion,
            $secondFile->contentLength,
            $secondFile->sha256,
        );
        $access = $this->access($secondFile->objectReferenceForAuthorizedRetrieval());
        $evidenceForFirstFile = $this->evidence($manifest, $access);

        try {
            (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
                $manifest,
                $this->availability($manifest),
                new DateTimeImmutable('2026-02-04T00:00:00Z'),
                $this->request($manifest),
                $secondFile->fileId,
                $access,
                $evidenceForFirstFile->downloadOperationId,
                $evidenceForFirstFile,
            );
            self::fail('Download evidence for another file was reused.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export download is unavailable.', $exception->getMessage());
        }

        self::assertFalse($reader->wasRead);
    }

    public function test_download_closes_at_the_package_bound_routine_expiry(): void
    {
        $manifest = $this->manifest([]);
        $file = $this->file($manifest);
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $access = $this->access($reference);
        $availability = $this->availability($manifest);

        try {
            (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
                $manifest, $availability, $availability->expiresAt, $this->request($manifest),
                $file->fileId, $access,
                ($evidence = $this->evidence($manifest, $access))->downloadOperationId, $evidence,
            );
            self::fail('Expired customer export package was retrieved.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export download is unavailable.', $exception->getMessage());
        }

        self::assertFalse($reader->wasRead);
    }

    public function test_verified_offboarding_package_remains_available_within_its_thirty_day_window(): void
    {
        $manifest = $this->manifest([]);
        $file = $this->file($manifest);
        $reference = $file->objectReferenceForAuthorizedRetrieval();
        $reader = new FakeCustomerExportContentReader($reference, $file->objectVersion,
            $file->contentLength, $file->sha256);
        $access = $this->access($reference);
        $readyAt = new DateTimeImmutable('2026-02-03T00:00:00Z');
        $offboarding = OffboardingDownloadWindow::open(
            $manifest->packageId, $readyAt, new DateTimeImmutable('2026-02-04T00:00:00Z'),
            true, true, true,
        );
        $availability = CustomerExportAvailabilityWindow::offboarding($manifest, $offboarding);
        $evidence = $this->evidence($manifest, $access);
        $result = (new VerifiedCustomerExportFileRetrieval($reader))->retrieve(
            $manifest,
            $availability,
            new DateTimeImmutable('2026-02-18T00:00:00Z'),
            $this->request($manifest),
            $file->fileId,
            $access,
            $evidence->downloadOperationId,
            $evidence,
        );

        self::assertSame($evidence, $result->evidence);
        $content = $result->content;
        self::assertSame($reference, $content->reference);
        self::assertTrue($reader->wasRead);
        fclose($content->stream);
    }

    private function manifest(array $missing): CustomerExportManifest
    {
        $manifest = new CustomerExportManifest(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            CustomerExportRequestLifecycle::selectionFingerprint(
                'organization', 'organization:customer-1', 'json_v1', ['business.records'],
                new DateTimeImmutable('2026-02-01T00:00:00Z'),
            ), 'organization',
            'organization:customer-1', 'json_v1', ['business.records'], ['business.records' => 1],
            [], $missing, new DateTimeImmutable('2026-02-01T00:00:00Z'),
            new DateTimeImmutable('2026-02-02T00:00:00Z'), [new CustomerExportFile(
                'file:export-1', ObjectStorageReference::fromStrings('exports', 'internal-object'), 3, strlen('export-file'),
                hash('sha256', 'export-file'), 'source:business-record-collection', true, 'key-reference:secret',
            )], ['source:business-record-collection'],
        );

        return $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-02-03T00:00:00Z'), true,
        ));
    }

    private function evidence(
        CustomerExportManifest $manifest,
        ObjectStorageAccessRequest $access,
        ?bool $authority = true,
        ?string $auditEvidenceReference = 'audit:export-download-1',
    ): CustomerExportDownloadEvidence {
        $file = $this->file($manifest);

        return new CustomerExportDownloadEvidence(
            CanonicalIdentifier::generate(),
            $manifest->packageId, $access->actor, $access->context, $manifest->scopeReference,
            $manifest->fingerprint(), $file->fileId,
            $file->objectReferenceForAuthorizedRetrieval(), $file->objectVersion,
            $authority, true, true, true, true, $auditEvidenceReference,
        );
    }

    private function file(CustomerExportManifest $manifest): CustomerExportFile
    {
        $file = $manifest->files[0] ?? null;
        if (! $file instanceof CustomerExportFile) {
            throw new InvalidArgumentException('Customer export file fixture is unavailable.');
        }

        return $file;
    }

    private function request(CustomerExportManifest $manifest): CustomerExportRequestPlan
    {
        return new CustomerExportRequestPlan(
            $manifest->operationId, $manifest->authorizedContext, $manifest->scopeReference,
            $manifest->schemaVersion, $manifest->selectedTypeIds, $manifest->sourceCutoff,
            $manifest->requestSelectionFingerprint,
            'export_authority:proof-1',
            'audit:export-request-1',
        );
    }

    private function availability(CustomerExportManifest $manifest): CustomerExportAvailabilityWindow
    {
        return CustomerExportAvailabilityWindow::routine(
            $manifest,
            new DateTimeImmutable('2026-02-03T00:00:00Z'),
        );
    }

    private function access(ObjectStorageReference $reference, string $purpose = 'customer_export'): ObjectStorageAccessRequest
    {
        return new ObjectStorageAccessRequest(
            $reference, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $purpose,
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
        private string $payload = 'export-file',
    ) {}

    public function read(ObjectStorageAccessRequest $request, string $reason): ObjectStorageRetrievedContent
    {
        $this->wasRead = true;
        $this->lastStream = fopen('php://memory', 'r+');
        fwrite($this->lastStream, $this->payload);
        rewind($this->lastStream);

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
