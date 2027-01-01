<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\OperationalCopyRemovalEligibility;
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Domain\DataGovernance\OffboardingWindowOutcome;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OperationalCopyRemovalEligibilityTest extends TestCase
{
    public function test_verified_archive_and_existing_disposal_gates_prepare_one_copy_removal(): void
    {
        $archive = $this->verifiedArchive();
        $target = ObjectStorageReference::fromStrings('business', 'copy-1');
        $plan = OperationalCopyRemovalEligibility::plan(
            CanonicalIdentifier::generate(), $target, $this->logicalTarget(), ObjectStorageObjectKind::Original, 2,
            $this->purpose(), $archive, false, null, $this->disposalEvidence(),
        );

        self::assertSame($target, $plan->targetReference);
        self::assertSame('business:records-1', $plan->targetLogicalReference->key());
        self::assertSame(ObjectStorageObjectKind::Original, $plan->targetKind);
        self::assertSame(2, $plan->expectedTargetVersion);
        self::assertSame($archive->archiveId, $plan->verifiedArchiveId);
        self::assertFalse($plan->closureRelated);
    }

    public function test_closure_removal_requires_completed_verified_availability_window(): void
    {
        foreach ([null, OffboardingWindowOutcome::NotElapsed, OffboardingWindowOutcome::AccessUnavailable,
            OffboardingWindowOutcome::PackageUnverified] as $outcome) {
            try {
                OperationalCopyRemovalEligibility::plan(
                    CanonicalIdentifier::generate(), ObjectStorageReference::fromStrings('business', 'copy-1'),
                    $this->logicalTarget(),
                    ObjectStorageObjectKind::Original, 1, $this->purpose(), $this->verifiedArchive(), true,
                    $outcome, $this->disposalEvidence(),
                );
                self::fail('Closure copy removal proceeded without a completed availability window.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Operational copy removal is not eligible.', $exception->getMessage());
            }
        }

        $plan = OperationalCopyRemovalEligibility::plan(
            CanonicalIdentifier::generate(), ObjectStorageReference::fromStrings('business', 'copy-2'),
            $this->logicalTarget(),
            ObjectStorageObjectKind::Migrated, 3, $this->purpose(), $this->verifiedArchive(), true,
            OffboardingWindowOutcome::CompletedForFurtherEvaluation, $this->disposalEvidence(),
        );
        self::assertTrue($plan->closureRelated);
    }

    public function test_unverified_or_archive_target_and_any_existing_disposal_gate_blocks_plan(): void
    {
        $manifest = $this->archive();
        $target = ObjectStorageReference::fromStrings('business', 'copy-1');
        $calls = [
            [$manifest, ObjectStorageObjectKind::Original, $this->disposalEvidence()],
            [$this->verifiedArchive(), ObjectStorageObjectKind::Archive, $this->disposalEvidence()],
        ];
        $incomplete = $this->disposalEvidence();
        $incomplete['preservation_clear'] = null;
        $calls[] = [$this->verifiedArchive(), ObjectStorageObjectKind::Original, $incomplete];

        foreach ($calls as [$archive, $kind, $evidence]) {
            try {
                OperationalCopyRemovalEligibility::plan(
                    CanonicalIdentifier::generate(), $target, $this->logicalTarget(), $kind, 1,
                    $this->purpose(), $archive, false, null, $evidence,
                );
                self::fail('An ineligible copy removal plan was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Operational copy removal is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_target_version_and_archive_eligibility_are_required(): void
    {
        foreach ([[0, true], [1, false]] as [$version, $archiveEligible]) {
            try {
                OperationalCopyRemovalEligibility::plan(
                    CanonicalIdentifier::generate(), ObjectStorageReference::fromStrings('business', 'copy-1'),
                    $this->logicalTarget(),
                    ObjectStorageObjectKind::Replica, $version, $this->purpose($archiveEligible), $this->verifiedArchive(),
                    false, null, $this->disposalEvidence(),
                );
                self::fail('Invalid target version or source policy eligibility was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Operational copy removal is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_copy_removal_requires_exact_logical_archive_coverage_and_registered_context(): void
    {
        foreach ([
            [$this->logicalTarget(), $this->purpose(), $this->verifiedArchive('unit')],
            [ObjectStorageLogicalReference::fromStrings('business', 'other-record'), $this->purpose(), $this->verifiedArchive()],
            [$this->logicalTarget(), $this->purposeWithContexts(['unit']), $this->verifiedArchive()],
        ] as [$logicalTarget, $purpose, $archive]) {
            try {
                OperationalCopyRemovalEligibility::plan(
                    CanonicalIdentifier::generate(),
                    ObjectStorageReference::fromStrings('business', 'copy-1'),
                    $logicalTarget,
                    ObjectStorageObjectKind::Original,
                    1,
                    $purpose,
                    $archive,
                    false,
                    null,
                    $this->disposalEvidence(),
                );
                self::fail('Operational copy removal accepted unrelated archive coverage.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Operational copy removal is not eligible.', $exception->getMessage());
            }
        }
    }

    private function archive(string $scope = 'business'): ArchiveManifest
    {
        return new ArchiveManifest(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), $scope, 'organization',
            new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-02T00:00:00Z'),
            'json_v1', 'adapter_v1', 'key:archive:v1',
            [new ArchiveManifestSegment(
                'segment:records-1', ObjectStorageReference::fromStrings('archive', 'object-1'), 1,
                'business_records', 'schema_v1', 2, 4, hash('sha256', 'data'),
                ObjectStorageLogicalReference::fromStrings('business', 'records-1'),
            )],
        );
    }

    private function verifiedArchive(string $scope = 'business'): ArchiveManifest
    {
        $archive = $this->archive($scope);

        return $archive->withVerification(new ArchiveManifestVerification(
            CanonicalIdentifier::generate(), $archive->fingerprint(), new DateTimeImmutable('2026-01-03T00:00:00Z'),
            true, true, true, true, true, true,
        ));
    }

    private function purpose(bool $archiveEligible = true): RecordPurpose
    {
        return new RecordPurpose(
            'business.archive_source', 3, 'Business Records', 'Group 13 13.07', 'preserve in-scope records',
            'normal', false, ['organization'], 'created', 'retention.business', $archiveEligible, true, true,
            storage: 'registered store', access: 'existing owner contract', acceptance: 'GF-10A',
        );
    }

    /** @param list<string> $contexts */
    private function purposeWithContexts(array $contexts): RecordPurpose
    {
        return new RecordPurpose(
            'business.archive_source', 3, 'Business Records', 'Group 13 13.07', 'preserve in-scope records',
            'normal', false, $contexts, 'created', 'retention.business', true, true, true,
            storage: 'registered store', access: 'existing owner contract', acceptance: 'GF-10A',
        );
    }

    private function logicalTarget(): ObjectStorageLogicalReference
    {
        return ObjectStorageLogicalReference::fromStrings('business', 'records-1');
    }

    /** @return array<string, bool|null> */
    private function disposalEvidence(): array
    {
        return [
            'exact_target' => true,
            'current_version' => true,
            'authority' => true,
            'approval' => true,
            'lawful_basis' => true,
            'retention_complete' => true,
            'preservation_clear' => true,
            'hold_absent' => true,
            'dependencies_clear' => true,
            'copy_scope_verified' => true,
            'archive_export_satisfied' => true,
            'method_qualified' => true,
            'audit_ready' => true,
        ];
    }
}
