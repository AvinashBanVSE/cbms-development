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
            $operation, $archive, 4, 1, $current, $destination,
            $this->evidence($operation, $archive, 4, 1, $current, $destination),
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
        $operation = CanonicalIdentifier::generate();
        $unverified = $this->manifest();
        try {
            ArchiveProviderMigrationLifecycle::plan(
                $operation, $unverified, 1, 1, $current, $destination,
                $this->evidence($operation, $unverified, 1, 1, $current, $destination),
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
        $archive = $this->verifiedArchive();
        foreach ($parameters as $failed) {
            $values = array_fill_keys($parameters, true);
            $values[$failed] = null;
            $operation = CanonicalIdentifier::generate();
            try {
                ArchiveProviderMigrationLifecycle::plan(
                    $operation, $archive, 1, 1, $current, $destination,
                    $this->evidence($operation, $archive, 1, 1, $current, $destination, $values),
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
        $operation = CanonicalIdentifier::generate();
        try {
            ArchiveProviderMigrationLifecycle::plan(
                $operation, $archive, 1, 1, $reference, $reference,
                $this->evidence($operation, $archive, 1, 1, $reference, $reference),
            );
            self::fail('A no-op provider migration was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
        }

        try {
            $operation = CanonicalIdentifier::generate();
            $destination = ObjectStorageReference::fromStrings('archive', 'destination-object');
            ArchiveProviderMigrationLifecycle::plan(
                $operation, $archive, 0, 1, $reference, $destination,
                $this->evidence($operation, $archive, 0, 1, $reference, $destination),
            );
            self::fail('A missing expected archive version was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
        }
    }

    public function test_current_object_must_be_bound_to_the_verified_source_manifest(): void
    {
        $archive = $this->verifiedArchive();
        $current = ObjectStorageReference::fromStrings('archive', 'unlisted-object');
        $destination = ObjectStorageReference::fromStrings('archive', 'destination-object');
        $operation = CanonicalIdentifier::generate();
        try {
            ArchiveProviderMigrationLifecycle::plan(
                $operation, $archive, 1, 1, $current, $destination,
                $this->evidence($operation, $archive, 1, 1, $current, $destination),
            );
            self::fail('A source object outside the verified manifest was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
        }

        try {
            $current = ObjectStorageReference::fromStrings('archive', 'current-object');
            ArchiveProviderMigrationLifecycle::plan(
                $operation, $archive, 1, 2, $current, $destination,
                $this->evidence($operation, $archive, 1, 2, $current, $destination),
            );
            self::fail('A stale source object version was accepted for archive migration.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
        }
    }

    public function test_migration_evidence_cannot_be_reused_for_another_operation_or_destination(): void
    {
        $archive = $this->verifiedArchive();
        $operation = CanonicalIdentifier::generate();
        $current = ObjectStorageReference::fromStrings('archive', 'current-object');
        $destination = ObjectStorageReference::fromStrings('archive', 'destination-object');
        $evidence = $this->evidence($operation, $archive, 2, 1, $current, $destination);

        foreach ([
            [CanonicalIdentifier::generate(), $destination],
            [$operation, ObjectStorageReference::fromStrings('archive', 'other-destination')],
        ] as [$attemptOperation, $attemptDestination]) {
            try {
                ArchiveProviderMigrationLifecycle::plan(
                    $attemptOperation, $archive, 2, 1, $current, $attemptDestination, $evidence,
                );
                self::fail('Evidence for another archive migration operation was reused.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive provider migration is not eligible.', $exception->getMessage());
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
        int $archiveVersion,
        int $objectVersion,
        ObjectStorageReference $current,
        ObjectStorageReference $destination,
        array $overrides = [],
    ): ArchiveProviderMigrationEvidence {
        $parameters = [
            'migrationAuthorityVerified', 'destinationProviderQualified', 'destinationRegionApproved',
            'formatAndSchemaCompatible', 'encryptionAndKeyRecoverable', 'holdsAndRetentionPreserved',
            'dependenciesAndManifestEquivalent', 'destinationRetrievalVerified',
            'scopeAndLogicalAccountingReconciled', 'mandatoryAuditAvailable',
        ];
        $values = array_replace(array_fill_keys($parameters, true), $overrides);

        return new ArchiveProviderMigrationEvidence(
            $operation,
            $archive->archiveId,
            $archive->fingerprint(),
            $archiveVersion,
            $objectVersion,
            $current,
            $destination,
            ...array_values($values),
        );
    }
}
