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
        $plan = ArchiveExportLifecycle::plan(
            $operation, $archive, 5, 'authorized records export',
            $this->evidence($operation, $archive, 5, 'authorized records export'),
        );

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
            $operation = CanonicalIdentifier::generate();
            $archive = $this->verifiedArchive();
            try {
                ArchiveExportLifecycle::plan(
                    $operation, $archive, 1, 'export',
                    $this->evidence($operation, $archive, 1, 'export', [$failed => null]),
                );
                self::fail("Unresolved export gate {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive export is not eligible.', $exception->getMessage());
            }
        }

        try {
            $archive = $this->manifest();
            $operation = CanonicalIdentifier::generate();
            ArchiveExportLifecycle::plan(
                $operation, $archive, 1, 'export', $this->evidence($operation, $archive, 1, 'export'),
            );
            self::fail('Unverified archive was eligible for export.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive export is not eligible.', $exception->getMessage());
        }
    }

    public function test_export_evidence_cannot_be_reused_for_another_operation_or_manifest(): void
    {
        $archive = $this->verifiedArchive();
        $operation = CanonicalIdentifier::generate();
        $evidence = $this->evidence($operation, $archive, 4, 'authorized records export');

        foreach ([
            [CanonicalIdentifier::generate(), $archive, 4, 'authorized records export'],
            [$operation, $archive, 5, 'authorized records export'],
            [$operation, $archive, 4, 'another purpose'],
            [$operation, $this->verifiedArchive(), 4, 'authorized records export'],
        ] as [$attemptOperation, $attemptArchive, $version, $purpose]) {
            try {
                ArchiveExportLifecycle::plan($attemptOperation, $attemptArchive, $version, $purpose, $evidence);
                self::fail('Evidence for another archive export request was reused.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive export is not eligible.', $exception->getMessage());
            }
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
            true, true, true, true, true, true, 'audit:archive-verification-1',
        ));
    }

    /** @param array<string, ?bool> $overrides */
    private function evidence(
        CanonicalIdentifier $operation,
        ArchiveManifest $archive,
        int $version,
        string $purpose,
        array $overrides = [],
    ): ArchiveExportEvidence {
        $fields = array_fill_keys([
            'archiveQualified', 'generationAuthorityCurrent', 'scopeAndTenantAuthorized', 'retentionAndHoldChecked',
            'classificationAndDependenciesChecked', 'temporaryPackageProtectionAvailable', 'auditAvailable',
        ], true);
        $fields = array_replace($fields, $overrides);

        return new ArchiveExportEvidence(
            $operation, $archive->archiveId, $archive->fingerprint(), $version, $purpose,
            ...array_values($fields),
        );
    }
}
