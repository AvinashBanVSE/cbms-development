<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Domain\DataGovernance\ArchiveRestoreMode;
use App\Domain\DataGovernance\ArchiveRestoreRequestEvidence;
use App\Domain\DataGovernance\ArchiveRestoreRequestLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveRestoreRequestLifecycleTest extends TestCase
{
    public function test_eligible_restore_is_bound_to_verified_source_and_restricted_staging(): void
    {
        $source = $this->verifiedArchive();
        $operation = CanonicalIdentifier::generate();
        $plan = ArchiveRestoreRequestLifecycle::plan(
            $operation, $source, 3, 'organization:current', ArchiveRestoreMode::IsolatedInspection,
            'integrity verification', 'record:exact', 8, $this->evidence(),
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($source->archiveId, $plan->archiveId);
        self::assertSame($source->fingerprint(), $plan->sourceManifestFingerprint);
        self::assertSame(3, $plan->sourceArchiveVersion);
        self::assertSame('organization:current', $plan->destinationContext);
        self::assertSame(ArchiveRestoreMode::IsolatedInspection, $plan->mode);
        self::assertSame('record:exact', $plan->targetIdentity);
        self::assertSame(8, $plan->expectedTargetVersion);
        self::assertTrue($plan->stageAccessRestricted);
        self::assertTrue($plan->suppressExternalEffects);
        self::assertTrue($plan->requiresSeparatePublicationAuthority);
    }

    public function test_each_unresolved_authority_restriction_or_conflict_gate_fails_closed(): void
    {
        $fields = [
            'sourceArchiveQualified', 'restoreAuthorityCurrent', 'destinationContextAuthorized',
            'modeSeparatelyApproved', 'dependenciesSupported', 'currentRestrictionsChecked',
            'disposalAndErasureMarkersClear', 'targetConflictChecked', 'targetIdentityApproved', 'auditAvailable',
        ];
        foreach ($fields as $failed) {
            $values = array_fill_keys($fields, true);
            $values[$failed] = null;
            try {
                $this->plan(new ArchiveRestoreRequestEvidence(...array_values($values)));
                self::fail("Unresolved restore gate {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore request is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_unverified_source_and_incomplete_restore_identity_are_rejected(): void
    {
        try {
            ArchiveRestoreRequestLifecycle::plan(
                CanonicalIdentifier::generate(), $this->manifest(), 1, 'organization:current',
                ArchiveRestoreMode::MissingRepresentationRecovery, 'recovery', 'record:exact', 1, $this->evidence(),
            );
            self::fail('Unverified archive was eligible for restoration.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive restore request is not eligible.', $exception->getMessage());
        }

        foreach ([['', 'purpose', null, null], ['organization:current', ' ', null, null],
            ['organization:current', 'recovery', ' ', 1], ['organization:current', 'recovery', 'record:exact', -1]] as [$context, $purpose, $identity, $version]) {
            try {
                ArchiveRestoreRequestLifecycle::plan(
                    CanonicalIdentifier::generate(), $this->verifiedArchive(), 1, $context,
                    ArchiveRestoreMode::MissingRepresentationRecovery, $purpose, $identity, $version, $this->evidence(),
                );
                self::fail('Incomplete or invalid restore identity was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore request is not eligible.', $exception->getMessage());
            }
        }
    }

    private function plan(ArchiveRestoreRequestEvidence $evidence): void
    {
        ArchiveRestoreRequestLifecycle::plan(
            CanonicalIdentifier::generate(), $this->verifiedArchive(), 1, 'organization:current',
            ArchiveRestoreMode::ApprovedContinuityReconstruction, 'approved reconstruction', null, null, $evidence,
        );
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

    private function evidence(): ArchiveRestoreRequestEvidence
    {
        return new ArchiveRestoreRequestEvidence(true, true, true, true, true, true, true, true, true, true);
    }
}
