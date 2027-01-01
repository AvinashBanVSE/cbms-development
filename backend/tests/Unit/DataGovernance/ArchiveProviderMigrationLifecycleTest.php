<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Domain\DataGovernance\ArchiveProviderMigrationEvidence;
use App\Domain\DataGovernance\ArchiveProviderMigrationLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveProviderMigrationLifecycleTest extends TestCase
{
    public function test_qualified_equivalent_destination_yields_fenced_cutover_plan(): void
    {
        $archive = $this->verifiedArchive();
        $current = ObjectStorageReference::fromStrings('archive', 'current-object');
        $destination = ObjectStorageReference::fromStrings('archive', 'destination-object');
        $operation = CanonicalIdentifier::generate();
        $plan = ArchiveProviderMigrationLifecycle::plan(
            $operation, $archive, 4, 1, $current, $destination, $this->evidence(),
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($archive->archiveId, $plan->archiveId);
        self::assertSame($archive->fingerprint(), $plan->sourceManifestFingerprint);
        self::assertSame(4, $plan->expectedArchiveVersion);
        self::assertSame(1, $plan->expectedObjectVersion);
        self::assertSame($current, $plan->currentObjectReference);
        self::assertSame($destination, $plan->destinationObjectReference);
        self::assertTrue($plan->retainCurrentCopyUntilDestinationVerified);
        self::assertTrue($plan->switchAuthoritativeReferenceOnlyAfterVerification);
    }

    public function test_unverified_source_or_any_unresolved_destination_gate_blocks_migration(): void
    {
        $current = ObjectStorageReference::fromStrings('archive', 'current-object');
        $destination = ObjectStorageReference::fromStrings('archive', 'destination-object');
        try {
            ArchiveProviderMigrationLifecycle::plan(
                CanonicalIdentifier::generate(), $this->manifest(), 1, 1, $current, $destination, $this->evidence(),
            );
            self::fail('Unverified source archive was eligible for provider migration.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
        }

        $parameters = [
            'migrationAuthorityVerified', 'destinationProviderQualified', 'destinationRegionApproved',
            'formatAndSchemaCompatible', 'encryptionAndKeyRecoverable', 'holdsAndRetentionPreserved',
            'dependenciesAndManifestEquivalent', 'destinationRetrievalVerified',
            'scopeAndLogicalAccountingReconciled', 'mandatoryAuditAvailable',
        ];
        foreach ($parameters as $failed) {
            $values = array_fill_keys($parameters, true);
            $values[$failed] = null;
            try {
                ArchiveProviderMigrationLifecycle::plan(
                    CanonicalIdentifier::generate(), $this->verifiedArchive(), 1, 1, $current, $destination,
                    new ArchiveProviderMigrationEvidence(...array_values($values)),
                );
                self::fail("Unresolved migration gate {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_same_object_and_missing_archive_version_are_rejected(): void
    {
        $archive = $this->verifiedArchive();
        $reference = ObjectStorageReference::fromStrings('archive', 'same-object');
        try {
            ArchiveProviderMigrationLifecycle::plan(
                CanonicalIdentifier::generate(), $archive, 1, 1, $reference, $reference, $this->evidence(),
            );
            self::fail('A no-op provider migration was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
        }

        try {
            ArchiveProviderMigrationLifecycle::plan(
                CanonicalIdentifier::generate(), $archive, 0, 1, $reference,
                ObjectStorageReference::fromStrings('archive', 'destination-object'), $this->evidence(),
            );
            self::fail('A missing expected archive version was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
        }
    }

    public function test_current_object_must_be_bound_to_the_verified_source_manifest(): void
    {
        try {
            ArchiveProviderMigrationLifecycle::plan(
                CanonicalIdentifier::generate(), $this->verifiedArchive(), 1, 1,
                ObjectStorageReference::fromStrings('archive', 'unlisted-object'),
                ObjectStorageReference::fromStrings('archive', 'destination-object'), $this->evidence(),
            );
            self::fail('A source object outside the verified manifest was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
        }

        try {
            ArchiveProviderMigrationLifecycle::plan(
                CanonicalIdentifier::generate(), $this->verifiedArchive(), 1, 2,
                ObjectStorageReference::fromStrings('archive', 'current-object'),
                ObjectStorageReference::fromStrings('archive', 'destination-object'), $this->evidence(),
            );
            self::fail('A stale source object version was accepted for archive migration.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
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

    private function evidence(): ArchiveProviderMigrationEvidence
    {
        return new ArchiveProviderMigrationEvidence(true, true, true, true, true, true, true, true, true, true);
    }
}
