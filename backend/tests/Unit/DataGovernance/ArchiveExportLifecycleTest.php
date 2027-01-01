<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveExportEvidence;
use App\Domain\DataGovernance\ArchiveExportLifecycle;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveExportLifecycleTest extends TestCase
{
    public function test_verified_export_is_version_bound_and_requires_separate_download_authority(): void
    {
        $archive = $this->verifiedArchive();
        $operation = CanonicalIdentifier::generate();
        $plan = ArchiveExportLifecycle::plan($operation, $archive, 5, 'authorized records export', $this->evidence());

        self::assertSame($operation, $plan->operationId);
        self::assertSame($archive->archiveId, $plan->archiveId);
        self::assertSame(5, $plan->expectedArchiveVersion);
        self::assertSame($archive->fingerprint(), $plan->manifestFingerprint);
        self::assertTrue($plan->temporaryPackageProtected);
        self::assertTrue($plan->downloadAuthorityMustBeRevalidated);
        self::assertTrue($plan->humanFacingStorageLinkProhibited);
    }

    public function test_every_unresolved_export_gate_and_unverified_source_is_rejected(): void
    {
        $fields = [
            'archiveQualified', 'generationAuthorityCurrent', 'scopeAndTenantAuthorized', 'retentionAndHoldChecked',
            'classificationAndDependenciesChecked', 'temporaryPackageProtectionAvailable', 'auditAvailable',
        ];
        foreach ($fields as $failed) {
            $values = array_fill_keys($fields, true);
            $values[$failed] = null;
            try {
                ArchiveExportLifecycle::plan(
                    CanonicalIdentifier::generate(), $this->verifiedArchive(), 1, 'export',
                    new ArchiveExportEvidence(...array_values($values)),
                );
                self::fail("Unresolved export gate {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive export is not eligible.', $exception->getMessage());
            }
        }

        try {
            ArchiveExportLifecycle::plan(
                CanonicalIdentifier::generate(), $this->manifest(), 1, 'export', $this->evidence(),
            );
            self::fail('Unverified archive was eligible for export.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive export is not eligible.', $exception->getMessage());
        }
    }

    private function manifest(): ArchiveManifest
    {
        return new ArchiveManifest(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'business', 'organization',
            new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z'),
            'json_v1', 'adapter_v1', 'key:archive:v1',
            [new ArchiveManifestSegment(
                'segment:records-1', ObjectStorageReference::fromStrings('archive', 'current-object'), 1,
                'business_records', 'schema_v1', 2, 4, hash('sha256', 'data'),
                ObjectStorageLogicalReference::fromStrings('business', 'records-1'),
            )],
        );
    }

    private function verifiedArchive(): ArchiveManifest
    {
        $manifest = $this->manifest();

        return $manifest->withVerification(new ArchiveManifestVerification(
            CanonicalIdentifier::generate(), $manifest->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'),
            true, true, true, true, true, true,
        ));
    }

    private function evidence(): ArchiveExportEvidence
    {
        return new ArchiveExportEvidence(true, true, true, true, true, true, true);
    }
}
