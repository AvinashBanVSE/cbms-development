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
            'integrity verification', 'record:exact', 8,
            $this->evidence($operation, $source, 3, 'organization:current', ArchiveRestoreMode::IsolatedInspection,
                'integrity verification', 'record:exact', 8),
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

    public function test_isolated_inspection_can_use_restricted_staging_without_a_live_target_binding(): void
    {
        $source = $this->verifiedArchive();
        $operation = CanonicalIdentifier::generate();
        $plan = ArchiveRestoreRequestLifecycle::plan(
            $operation, $source, 3, 'organization:current', ArchiveRestoreMode::IsolatedInspection,
            'integrity verification', null, null,
            $this->evidence($operation, $source, 3, 'organization:current', ArchiveRestoreMode::IsolatedInspection,
                'integrity verification', null, null),
        );

        self::assertNull($plan->targetIdentity);
        self::assertNull($plan->expectedTargetVersion);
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
            $source = $this->verifiedArchive();
            $operation = CanonicalIdentifier::generate();
            try {
                ArchiveRestoreRequestLifecycle::plan(
                    $operation, $source, 1, 'organization:current', ArchiveRestoreMode::ApprovedContinuityReconstruction,
                    'approved reconstruction', 'record:exact', 0,
                    $this->evidence($operation, $source, 1, 'organization:current',
                        ArchiveRestoreMode::ApprovedContinuityReconstruction, 'approved reconstruction', 'record:exact', 0,
                        [$failed => null]),
                );
                self::fail("Unresolved restore gate {$failed} was accepted.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore request is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_unverified_source_and_incomplete_restore_identity_are_rejected(): void
    {
        try {
            $source = $this->manifest();
            $operation = CanonicalIdentifier::generate();
            ArchiveRestoreRequestLifecycle::plan(
                $operation, $source, 1, 'organization:current',
                ArchiveRestoreMode::MissingRepresentationRecovery, 'recovery', 'record:exact', 1,
                $this->evidence($operation, $source, 1,
                    'organization:current', ArchiveRestoreMode::MissingRepresentationRecovery, 'recovery', 'record:exact', 1),
            );
            self::fail('Unverified archive was eligible for restoration.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive restore request is not eligible.', $exception->getMessage());
        }

        foreach ([
            ['', 'purpose', 'record:exact', 1],
            ['organization:current', ' ', 'record:exact', 1],
            ['organization:current', 'recovery', ' ', 1],
            ['organization:current', 'recovery', 'record:exact', -1],
            ['organization:current', 'recovery', null, 1],
            ['organization:current', 'recovery', 'record:exact', null],
            ['organization:current', 'recovery', null, null],
        ] as [$context, $purpose, $identity, $version]) {
            $source = $this->verifiedArchive();
            $operation = CanonicalIdentifier::generate();
            try {
                ArchiveRestoreRequestLifecycle::plan(
                    $operation, $source, 1, $context,
                    ArchiveRestoreMode::MissingRepresentationRecovery, $purpose, $identity, $version,
                    $this->evidence($operation, $source, 1,
                        $context, ArchiveRestoreMode::MissingRepresentationRecovery, $purpose, $identity, $version),
                );
                self::fail('Incomplete or invalid restore identity was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore request is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_control_characters_and_invalid_utf8_in_scope_text_are_rejected(): void
    {
        foreach ([
            ["organization:\ncurrent", 'recovery', 'record:exact'],
            ['organization:current', "recover\0y", 'record:exact'],
            ['organization:current', 'recovery', "record:\x7fexact"],
            ["organization:\xFFcurrent", 'recovery', 'record:exact'],
        ] as [$context, $purpose, $target]) {
            $source = $this->verifiedArchive();
            $operation = CanonicalIdentifier::generate();
            try {
                ArchiveRestoreRequestLifecycle::plan(
                    $operation, $source, 1, $context,
                    ArchiveRestoreMode::MissingRepresentationRecovery, $purpose, $target, 1,
                    $this->evidence(
                        $operation, $source, 1, $context,
                        ArchiveRestoreMode::MissingRepresentationRecovery, $purpose, $target, 1,
                    ),
                );
                self::fail('Control or malformed text was accepted in restore scope.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore request is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_restore_evidence_cannot_be_reused_for_another_destination_or_target(): void
    {
        $source = $this->verifiedArchive();
        $operation = CanonicalIdentifier::generate();
        $evidence = $this->evidence($operation, $source, 1, 'organization:current',
            ArchiveRestoreMode::ApprovedContinuityReconstruction, 'approved reconstruction', 'record:one', 3);

        foreach ([['organization:other', 'record:one', 3], ['organization:current', 'record:two', 3]] as [$context, $target, $version]) {
            try {
                ArchiveRestoreRequestLifecycle::plan(
                    $operation, $source, 1, $context, ArchiveRestoreMode::ApprovedContinuityReconstruction,
                    'approved reconstruction', $target, $version, $evidence,
                );
                self::fail('Restore evidence was reused for another destination or target.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore request is not eligible.', $exception->getMessage());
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
            true, true, true, true, true, true,
        ));
    }

    private function evidence(
        CanonicalIdentifier $operation,
        ArchiveManifest $source,
        int $version,
        string $context,
        ArchiveRestoreMode $mode,
        string $purpose,
        ?string $targetIdentity,
        ?int $targetVersion,
        array $overrides = [],
    ): ArchiveRestoreRequestEvidence {
        $fields = array_fill_keys([
            'sourceArchiveQualified', 'restoreAuthorityCurrent', 'destinationContextAuthorized',
            'modeSeparatelyApproved', 'dependenciesSupported', 'currentRestrictionsChecked',
            'disposalAndErasureMarkersClear', 'targetConflictChecked', 'targetIdentityApproved', 'auditAvailable',
        ], true);
        $fields = array_replace($fields, $overrides);

        return new ArchiveRestoreRequestEvidence(
            $operation, $source->archiveId, $version, $source->fingerprint(), $context, $mode, $purpose,
            $targetIdentity, $targetVersion, ...array_values($fields),
        );
    }
}
