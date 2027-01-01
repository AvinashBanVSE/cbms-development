<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\OperationalCopyRemovalEligibility;
use App\Application\DataGovernance\OperationalCopyRemovalEvidence;
use App\Application\DataGovernance\OperationalCopyRemovalPlan;
use App\Application\DataGovernance\OperationalCopyRemovalWorkRegistration;
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\OffboardingDownloadWindow;
use App\Domain\DataGovernance\OffboardingWindowCompletionEvidence;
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
        $plan = $this->plan(
            CanonicalIdentifier::generate(), $target, $this->logicalTarget(), ObjectStorageObjectKind::Original, 2,
            $this->purpose(), $archive, false, null, $this->disposalEvidence(),
        );

        self::assertSame($target, $plan->targetReference);
        self::assertSame('business:records-1', $plan->targetLogicalReference->key());
        self::assertSame(ObjectStorageObjectKind::Original, $plan->targetKind);
        self::assertSame(2, $plan->expectedTargetVersion);
        self::assertSame($archive->archiveId, $plan->verifiedArchiveId);
        self::assertSame($archive->fingerprint(), $plan->verifiedArchiveFingerprint);
        self::assertSame('business.archive_source', $plan->recordPurposeCode);
        self::assertSame('retention.business', $plan->retentionPolicyCode);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $plan->disposalEvidenceFingerprint);
        self::assertSame($archive->sourceCutoff, $plan->sourceCutoff);
        self::assertFalse($plan->closureRelated);

        $work = OperationalCopyRemovalWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, 'copy_removal_authority:proof-1',
        );
        self::assertSame(GovernanceWorkKind::OperationalCopyRemoval, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame($plan->operationId, $work->logicalOperationId);
        self::assertSame($plan->sourceCutoff, $work->sourceCutoff);
        self::assertSame($plan->targetLogicalReference->key(), $work->sourceScope->key());
        self::assertSame($plan->targetReference->key(), $work->targetScope?->key());
        self::assertContains('archive:'.$plan->verifiedArchiveId->value, $work->versionReferences);
        self::assertContains('archive_manifest:'.$plan->verifiedArchiveFingerprint, $work->versionReferences);
        self::assertContains('record_purpose:'.$plan->recordPurposeCode, $work->versionReferences);
        self::assertContains('retention_policy:'.$plan->retentionPolicyCode, $work->versionReferences);
        self::assertContains('disposal_evidence:'.$plan->disposalEvidenceFingerprint, $work->versionReferences);
        self::assertContains('storage_object_version:'.$plan->expectedTargetVersion, $work->versionReferences);
    }

    public function test_closure_removal_requires_completed_verified_availability_window(): void
    {
        foreach ([null, OffboardingWindowOutcome::NotElapsed, OffboardingWindowOutcome::AccessUnavailable,
            OffboardingWindowOutcome::PackageUnverified] as $outcome) {
            try {
                $this->plan(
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

        $plan = $this->plan(
            CanonicalIdentifier::generate(), ObjectStorageReference::fromStrings('business', 'copy-2'),
            $this->logicalTarget(),
            ObjectStorageObjectKind::Migrated, 3, $this->purpose(), $this->verifiedArchive(), true,
            OffboardingWindowOutcome::CompletedForFurtherEvaluation, $this->disposalEvidence(),
        );
        self::assertTrue($plan->closureRelated);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $plan->offboardingWindowFingerprint);
        $work = OperationalCopyRemovalWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, 'copy_removal_authority:proof-2',
        );
        self::assertContains('offboarding_window:'.$plan->offboardingWindowFingerprint, $work->versionReferences);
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
                $this->plan(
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
                $this->plan(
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
                $this->plan(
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

    public function test_disposal_evidence_cannot_be_reused_for_another_copy_operation(): void
    {
        $archive = $this->verifiedArchive();
        $operation = CanonicalIdentifier::generate();
        $target = ObjectStorageReference::fromStrings('business', 'copy-1');
        $logicalTarget = $this->logicalTarget();
        $kind = ObjectStorageObjectKind::Original;
        $version = 2;
        $purpose = $this->purpose();
        $evidence = $this->evidence(
            $operation, $target, $logicalTarget, $kind, $version, $archive, false, null, null,
            $purpose, $this->disposalEvidence(),
        );

        try {
            OperationalCopyRemovalEligibility::plan(
                CanonicalIdentifier::generate(), $target, $logicalTarget, $kind, $version, $purpose,
                $archive, false, null, null, null, $evidence,
            );
            self::fail('Disposal evidence for another removal operation was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal is not eligible.', $exception->getMessage());
        }
    }

    public function test_operational_copy_removal_requires_safe_mandatory_audit_evidence(): void
    {
        $operation = CanonicalIdentifier::generate();
        $target = ObjectStorageReference::fromStrings('business', 'copy-1');
        $logicalTarget = $this->logicalTarget();
        $archive = $this->verifiedArchive();
        $purpose = $this->purpose();
        $evidence = $this->evidence(
            $operation, $target, $logicalTarget, ObjectStorageObjectKind::Original, 1,
            $archive, false, null, null, $purpose, $this->disposalEvidence(), 'unsafe audit reference',
        );

        try {
            OperationalCopyRemovalEligibility::plan(
                $operation, $target, $logicalTarget, ObjectStorageObjectKind::Original, 1,
                $purpose, $archive, false, null, null, null, $evidence,
            );
            self::fail('Copy removal without safe mandatory audit evidence was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal is not eligible.', $exception->getMessage());
        }
    }

    public function test_operational_copy_removal_requires_revalidation_references_from_owner_contracts(): void
    {
        $operation = CanonicalIdentifier::generate();
        $target = ObjectStorageReference::fromStrings('business', 'copy-1');
        $logicalTarget = $this->logicalTarget();
        $archive = $this->verifiedArchive();
        $purpose = $this->purpose();
        $evidence = $this->evidence(
            $operation, $target, $logicalTarget, ObjectStorageObjectKind::Original, 1,
            $archive, false, null, null, $purpose, $this->disposalEvidence(),
            'audit:copy-removal-eligibility-1', [],
        );

        try {
            OperationalCopyRemovalEligibility::plan(
                $operation, $target, $logicalTarget, ObjectStorageObjectKind::Original, 1,
                $purpose, $archive, false, null, null, null, $evidence,
            );
            self::fail('Copy removal without revalidation evidence references was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal is not eligible.', $exception->getMessage());
        }
    }

    public function test_completed_window_evidence_is_bound_to_the_exact_offboarding_window(): void
    {
        $archive = $this->verifiedArchive();
        $target = ObjectStorageReference::fromStrings('business', 'copy-1');
        $logicalTarget = $this->logicalTarget();
        $window = $this->offboardingWindow();
        $otherWindow = $this->offboardingWindow();
        $operation = CanonicalIdentifier::generate();
        $purpose = $this->purpose();
        $completion = new OffboardingWindowCompletionEvidence(
            $window->packageId, $window->packageReadyAt, $window->availableAt, $window->closesAt, true, true,
        );
        $evidence = $this->evidence(
            $operation, $target, $logicalTarget, ObjectStorageObjectKind::Original, 2, $archive,
            true, OffboardingWindowOutcome::CompletedForFurtherEvaluation, $otherWindow,
            $purpose, $this->disposalEvidence(),
        );

        try {
            OperationalCopyRemovalEligibility::plan(
                $operation, $target, $logicalTarget, ObjectStorageObjectKind::Original, 2, $purpose,
                $archive, true, $window, $window->closesAt, $completion, $evidence,
            );
            self::fail('Completion evidence for another offboarding package window was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal is not eligible.', $exception->getMessage());
        }
    }

    private function plan(
        CanonicalIdentifier $operation,
        ObjectStorageReference $target,
        ObjectStorageLogicalReference $logicalTarget,
        ObjectStorageObjectKind $kind,
        int $version,
        RecordPurpose $purpose,
        ArchiveManifest $archive,
        bool $closureRelated,
        ?OffboardingWindowOutcome $offboardingWindow,
        array $disposalEvidence,
    ): OperationalCopyRemovalPlan {
        $downloadWindow = $offboardingWindow === null ? null : $this->offboardingWindow();
        $evaluatedAt = $downloadWindow?->closesAt;
        $completionEvidence = $downloadWindow === null ? null : new OffboardingWindowCompletionEvidence(
            $downloadWindow->packageId,
            $downloadWindow->packageReadyAt,
            $downloadWindow->availableAt,
            $downloadWindow->closesAt,
            $offboardingWindow !== OffboardingWindowOutcome::PackageUnverified,
            $offboardingWindow !== OffboardingWindowOutcome::AccessUnavailable,
        );

        return OperationalCopyRemovalEligibility::plan(
            $operation, $target, $logicalTarget, $kind, $version, $purpose, $archive,
            $closureRelated, $downloadWindow, $evaluatedAt, $completionEvidence,
            $this->evidence(
                $operation, $target, $logicalTarget, $kind, $version, $archive,
                $closureRelated, $offboardingWindow, $downloadWindow, $purpose, $disposalEvidence,
            ),
        );
    }

    /** @param array<string, bool|null> $disposalEvidence */
    private function evidence(
        CanonicalIdentifier $operation,
        ObjectStorageReference $target,
        ObjectStorageLogicalReference $logicalTarget,
        ObjectStorageObjectKind $kind,
        int $version,
        ArchiveManifest $archive,
        bool $closureRelated,
        ?OffboardingWindowOutcome $offboardingWindow,
        ?OffboardingDownloadWindow $offboardingDownloadWindow,
        RecordPurpose $purpose,
        array $disposalEvidence,
        string $mandatoryAuditEvidenceReference = 'audit:copy-removal-eligibility-1',
        array $revalidationEvidenceReferences = [
            'authority:copy-removal-1',
            'evidence:dependencies-1',
            'evidence:preservation-1',
            'policy-version:1',
        ],
    ): OperationalCopyRemovalEvidence {
        return new OperationalCopyRemovalEvidence(
            $operation, $target, $logicalTarget, $kind, $version, $archive->archiveId, $archive->fingerprint(),
            $closureRelated, $offboardingWindow, $offboardingDownloadWindow?->fingerprint(),
            $purpose->code, $purpose->policyCode, $mandatoryAuditEvidenceReference,
            $revalidationEvidenceReferences, $disposalEvidence,
        );
    }

    private function offboardingWindow(): OffboardingDownloadWindow
    {
        $readyAt = new DateTimeImmutable('2026-01-01T00:00:00Z');

        return OffboardingDownloadWindow::open(
            CanonicalIdentifier::generate(), $readyAt, $readyAt->modify('+1 day'), true, true, true,
        );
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
            true, true, true, true, true, true, 'audit:archive-verification-1',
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
