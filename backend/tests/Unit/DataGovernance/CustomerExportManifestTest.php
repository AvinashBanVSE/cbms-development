<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportManifestVerification;
use App\Domain\DataGovernance\CustomerExportRequestLifecycle;
use App\Domain\DataGovernance\CustomerExportRequestPlan;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CustomerExportManifestTest extends TestCase
{
    public function test_verified_export_manifest_binds_scope_cutoff_contents_files_and_omissions(): void
    {
        $manifest = $this->manifest();
        $verified = $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-02-03T00:00:00Z'), true,
        ));

        self::assertTrue($verified->isVerified());
        self::assertSame('organization', $verified->authorizedContext);
        self::assertSame('organization:customer-1', $verified->scopeReference);
        self::assertSame(['account.identity', 'business.records'], $verified->selectedTypeIds);
        self::assertSame(['account.identity' => 1, 'business.records' => 12], $verified->includedCounts);
        self::assertSame(['field:provider_secret'], $verified->intentionallyOmittedReferences);
        self::assertSame(['record:unavailable-7'], $verified->missingOrFailedReferences);
        $request = new CustomerExportRequestPlan(
            $verified->operationId,
            $verified->authorizedContext,
            $verified->scopeReference,
            $verified->schemaVersion,
            $verified->selectedTypeIds,
            $verified->sourceCutoff,
            $verified->requestSelectionFingerprint,
            'export_authority:proof-1',
            'audit:export-request-1',
        );
        self::assertTrue($verified->correspondsToRequest($request));
        self::assertFalse($verified->correspondsToRequest(new CustomerExportRequestPlan(
            $request->operationId, $request->authorizedContext, $request->scopeReference,
            $request->schemaVersion, ['account.identity'], $request->sourceCutoff,
            CustomerExportRequestLifecycle::selectionFingerprint(
                $request->authorizedContext, $request->scopeReference, $request->schemaVersion,
                ['account.identity'], $request->sourceCutoff,
            ),
            $request->authorityEvidenceReference,
            $request->auditEvidenceReference,
        )));
        self::assertFalse($verified->isCompleteForAuthorizedScope());
        $file = $verified->files[0] ?? null;
        self::assertInstanceOf(CustomerExportFile::class, $file);
        self::assertSame('file:export-1', $file->fileId);
        self::assertSame(
            ['verified' => true, 'complete_for_authorized_scope' => false],
            json_decode(json_encode($verified, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR),
        );
        self::assertStringNotContainsString('key-reference:secret', json_encode($verified, JSON_THROW_ON_ERROR));
    }

    public function test_manifest_rejects_ambiguous_scope_and_content_coverage(): void
    {
        try {
            new CustomerExportManifest(
                CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
                CustomerExportRequestLifecycle::selectionFingerprint(
                    'organization', 'organization:customer-1', 'json_v1', ['business.records'],
                    new DateTimeImmutable('2026-02-01T00:00:00Z'),
                ), 'organization',
                'organization:customer-1', 'json_v1', ['business.records'], ['business.records' => -1],
                ['record:item-1'], ['record:item-1'], new DateTimeImmutable('2026-02-01T00:00:00Z'),
                new DateTimeImmutable('2026-02-02T00:00:00Z'), [], [],
            );
            self::fail('Overlapping omitted and failed content was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export manifest is unavailable.', $exception->getMessage());
        }
    }

    public function test_manifest_rejects_duplicate_file_identifiers(): void
    {
        $manifest = $this->manifest();
        $firstFile = $manifest->files[0] ?? null;
        self::assertInstanceOf(CustomerExportFile::class, $firstFile);
        $duplicateId = new CustomerExportFile(
            $firstFile->fileId,
            ObjectStorageReference::fromStrings('exports', 'different-object'),
            4,
            4096,
            hash('sha256', 'different-export-file'),
            'source:different-record-collection',
            true,
            'key-reference:secret',
        );

        try {
            new CustomerExportManifest(
                $manifest->packageId,
                $manifest->operationId,
                $manifest->requestSelectionFingerprint,
                $manifest->authorizedContext,
                $manifest->scopeReference,
                $manifest->schemaVersion,
                $manifest->selectedTypeIds,
                $manifest->includedCounts,
                $manifest->intentionallyOmittedReferences,
                $manifest->missingOrFailedReferences,
                $manifest->sourceCutoff,
                $manifest->generatedAt,
                [$firstFile, $duplicateId],
                $manifest->provenanceReferences,
            );
            self::fail('A duplicate customer export file identifier was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export manifest file inventory is unavailable.', $exception->getMessage());
        }
    }

    public function test_verification_does_not_survive_a_manifest_content_change(): void
    {
        $manifest = $this->manifest();
        $verified = $manifest->withVerification(new CustomerExportManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-02-03T00:00:00Z'), true,
        ));
        $changed = new CustomerExportManifest(
            $verified->packageId, $verified->operationId, $verified->requestSelectionFingerprint,
            $verified->authorizedContext,
            $verified->scopeReference, $verified->schemaVersion, $verified->selectedTypeIds,
            $verified->includedCounts, [], $verified->missingOrFailedReferences, $verified->sourceCutoff,
            $verified->generatedAt, $verified->files, $verified->provenanceReferences,
        );

        self::assertFalse($changed->isVerified());
        self::assertNotSame($verified->fingerprint(), $changed->fingerprint());
    }

    public function test_export_file_requires_encryption_and_a_protected_key_reference(): void
    {
        try {
            new CustomerExportFile(
                'file:export-2', ObjectStorageReference::fromStrings('exports', 'second-object'), 1, 1,
                hash('sha256', 'x'), 'source:record-set', false, 'key-reference:secret',
            );
            self::fail('Unencrypted customer export file was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Customer export file evidence is unavailable.', $exception->getMessage());
        }
    }

    private function manifest(): CustomerExportManifest
    {
        return new CustomerExportManifest(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            CustomerExportRequestLifecycle::selectionFingerprint(
                'organization', 'organization:customer-1', 'json_v1',
                ['account.identity', 'business.records'], new DateTimeImmutable('2026-02-01T00:00:00Z'),
            ), 'organization',
            'organization:customer-1', 'json_v1', ['account.identity', 'business.records'],
            ['account.identity' => 1, 'business.records' => 12], ['field:provider_secret'],
            ['record:unavailable-7'], new DateTimeImmutable('2026-02-01T00:00:00Z'),
            new DateTimeImmutable('2026-02-02T00:00:00Z'), [new CustomerExportFile(
                'file:export-1', ObjectStorageReference::fromStrings('exports', 'internal-object'), 3, 2048,
                hash('sha256', 'export-file'), 'source:business-record-collection', true, 'key-reference:secret',
            )], ['source:business-record-collection'],
        );
    }
}
