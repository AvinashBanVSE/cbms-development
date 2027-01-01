<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\OperationalCopyRemovalOutcomeEvidence;
use App\Application\DataGovernance\OperationalCopyRemovalOutcomeEvidenceBinding;
use App\Application\DataGovernance\OperationalCopyRemovalPlan;
use App\Application\DataGovernance\OperationalCopyRemovalWorkRegistration;
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageReference;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class OperationalCopyRemovalOutcomeEvidenceBindingTest extends TestCase
{
    public function test_confirmed_removal_binds_to_exact_registered_work(): void
    {
        [$plan, $work] = $this->registeredWork();

        OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches($work, $plan, $this->outcome($plan));
        self::assertSame($plan->operationId, $work->logicalOperationId);
        self::assertContains($plan->mandatoryAuditEvidenceReference, $work->versionReferences);
        foreach ($plan->revalidationEvidenceReferences as $reference) {
            self::assertContains($reference, $work->versionReferences);
        }
    }

    public function test_closure_removal_outcome_requires_the_exact_offboarding_window_reference(): void
    {
        [$basePlan] = $this->registeredWork();
        $windowFingerprint = str_repeat('f', 64);
        $plan = new OperationalCopyRemovalPlan(
            $basePlan->operationId,
            $basePlan->targetReference,
            $basePlan->targetLogicalReference,
            $basePlan->targetKind,
            $basePlan->expectedTargetVersion,
            $basePlan->verifiedArchiveId,
            $basePlan->verifiedArchiveFingerprint,
            $basePlan->recordPurposeCode,
            $basePlan->retentionPolicyCode,
            $basePlan->disposalEvidenceFingerprint,
            $basePlan->mandatoryAuditEvidenceReference,
            $basePlan->revalidationEvidenceReferences,
            $basePlan->sourceCutoff,
            true,
            $windowFingerprint,
        );
        $work = OperationalCopyRemovalWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, 'copy_removal_authority:proof-2',
        );
        $outcome = $this->outcome($plan);
        $requiredWindowReference = 'offboarding_window:'.$windowFingerprint;

        OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches($work, $plan, $outcome);
        self::assertContains($requiredWindowReference, $work->versionReferences);
        try {
            OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches(
                $work, $plan, $this->outcome($plan, ['offboardingWindowStillCompleted' => false]),
            );
            self::fail('A no longer completed offboarding window was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal outcome does not match registered work.', $exception->getMessage());
        }

        $workWithoutWindow = new ControlledGovernanceWork(
            $work->workId,
            $work->logicalOperationId,
            $work->kind,
            $work->sourceScope,
            $work->targetScope,
            $work->selectionFingerprint,
            $work->authorityEvidenceReference,
            array_values(array_filter(
                $work->versionReferences,
                static fn (mixed $reference): bool => $reference !== $requiredWindowReference,
            )),
            $work->sourceCutoff,
            $work->dueAt,
            $work->expiresAt,
        );

        try {
            OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches($workWithoutWindow, $plan, $outcome);
            self::fail('Removal work without the exact offboarding window reference was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal outcome does not match registered work.', $exception->getMessage());
        }

        $missingRevalidationReference = $plan->revalidationEvidenceReferences[0];
        $withoutRevalidationEvidence = new ControlledGovernanceWork(
            $work->workId,
            $work->logicalOperationId,
            $work->kind,
            $work->sourceScope,
            $work->targetScope,
            $work->selectionFingerprint,
            $work->authorityEvidenceReference,
            array_values(array_filter(
                $work->versionReferences,
                static fn (mixed $reference): bool => $reference !== $missingRevalidationReference,
            )),
            $work->sourceCutoff,
            $work->dueAt,
            $work->expiresAt,
        );
        try {
            OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches(
                $withoutRevalidationEvidence, $plan, $this->outcome($plan),
            );
            self::fail('Removal work without a revalidation evidence reference was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal outcome does not match registered work.', $exception->getMessage());
        }
    }

    public function test_changed_selection_or_unconfirmed_removal_cannot_complete_work(): void
    {
        [$plan, $work] = $this->registeredWork();

        foreach ([
            ['expectedTargetVersion' => $plan->expectedTargetVersion + 1],
            ['targetLogicalReference' => ObjectStorageLogicalReference::fromStrings('business', 'other-record')],
            ['verifiedArchiveFingerprint' => str_repeat('b', 64)],
            ['recordPurposeCode' => 'business.other_purpose'],
            ['retentionPolicyCode' => 'retention.other'],
            ['disposalEvidenceFingerprint' => str_repeat('d', 64)],
            ['mandatoryAuditEvidenceReference' => 'audit:tampered-copy-removal'],
            ['revalidatedEvidenceReferences' => [
                'authority:copy-removal-1',
                'evidence:dependencies-other',
                'evidence:preservation-1',
                'policy-version:1',
            ]],
            ['revalidatedTargetVersion' => $plan->expectedTargetVersion + 1],
            ['currentAuthorityVerified' => false],
            ['targetVersionCurrent' => null],
            ['retentionAndLawfulPurposeVerified' => false],
            ['preservationCoverageClear' => null],
            ['dependenciesClear' => false],
            ['archiveStillVerified' => false],
            ['removalConfirmed' => false],
            ['removalConfirmed' => null],
        ] as $changes) {
            try {
                OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches($work, $plan, $this->outcome($plan, $changes));
                self::fail('Changed or unconfirmed copy removal was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Operational copy removal outcome does not match registered work.', $exception->getMessage());
            }
        }

        $tamperedWork = new ControlledGovernanceWork(
            $work->workId,
            $work->logicalOperationId,
            $work->kind,
            $work->sourceScope,
            $work->targetScope,
            hash('sha256', 'different operational copy selection'),
            $work->authorityEvidenceReference,
            $work->versionReferences,
            $work->sourceCutoff,
            $work->dueAt,
            $work->expiresAt,
        );
        try {
            OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches($tamperedWork, $plan, $this->outcome($plan));
            self::fail('Outcome for work with a changed registered copy selection was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal outcome does not match registered work.', $exception->getMessage());
        }

        $withoutAudit = new ControlledGovernanceWork(
            $work->workId,
            $work->logicalOperationId,
            $work->kind,
            $work->sourceScope,
            $work->targetScope,
            $work->selectionFingerprint,
            $work->authorityEvidenceReference,
            array_values(array_filter(
                $work->versionReferences,
                static fn (mixed $reference): bool => $reference !== $plan->mandatoryAuditEvidenceReference,
            )),
            $work->sourceCutoff,
            $work->dueAt,
            $work->expiresAt,
        );
        try {
            OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches($withoutAudit, $plan, $this->outcome($plan));
            self::fail('Removal work without mandatory audit evidence was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal outcome does not match registered work.', $exception->getMessage());
        }
    }

    public function test_outcome_requires_nonempty_sorted_unique_canonical_revalidation_references(): void
    {
        [$plan] = $this->registeredWork();

        foreach ([
            [],
            ['policy-version:1', 'evidence:dependencies-1'],
            ['authority:copy-removal-1', 'authority:copy-removal-1'],
            ['authority:copy-removal-1', 7],
            ['unsafe reference'],
        ] as $references) {
            try {
                $this->outcome($plan, ['revalidatedEvidenceReferences' => $references]);
                self::fail('Malformed final revalidation evidence references were accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Operational copy removal outcome evidence is unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_outcome_predating_the_archive_source_cutoff_is_rejected(): void
    {
        [$plan, $work] = $this->registeredWork();

        try {
            OperationalCopyRemovalOutcomeEvidenceBinding::assertMatches(
                $work,
                $plan,
                $this->outcome($plan, ['occurredAt' => new DateTimeImmutable('2025-12-31T23:59:59Z')]),
            );
            self::fail('Outcome before archive source cutoff was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Operational copy removal outcome does not match registered work.', $exception->getMessage());
        }
    }

    /** @return array{OperationalCopyRemovalPlan, ControlledGovernanceWork} */
    private function registeredWork(): array
    {
        $plan = new OperationalCopyRemovalPlan(
            CanonicalIdentifier::generate(),
            ObjectStorageReference::fromStrings('business', 'copy-1'),
            ObjectStorageLogicalReference::fromStrings('business', 'record-1'),
            ObjectStorageObjectKind::Original,
            3,
            CanonicalIdentifier::generate(),
            str_repeat('a', 64),
            'business.archive_source',
            'retention.business',
            str_repeat('c', 64),
            'audit:copy-removal-1',
            [
                'authority:copy-removal-1',
                'evidence:dependencies-1',
                'evidence:preservation-1',
                'policy-version:1',
            ],
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            false,
            null,
        );

        return [$plan, OperationalCopyRemovalWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, 'copy_removal_authority:proof-1',
        )];
    }

    /** @param array<string, mixed> $changes */
    private function outcome(OperationalCopyRemovalPlan $plan, array $changes = []): OperationalCopyRemovalOutcomeEvidence
    {
        $values = array_replace([
            'operationId' => $plan->operationId,
            'targetReference' => $plan->targetReference,
            'targetLogicalReference' => $plan->targetLogicalReference,
            'targetKind' => $plan->targetKind,
            'expectedTargetVersion' => $plan->expectedTargetVersion,
            'verifiedArchiveId' => $plan->verifiedArchiveId,
            'verifiedArchiveFingerprint' => $plan->verifiedArchiveFingerprint,
            'recordPurposeCode' => $plan->recordPurposeCode,
            'retentionPolicyCode' => $plan->retentionPolicyCode,
            'disposalEvidenceFingerprint' => $plan->disposalEvidenceFingerprint,
            'mandatoryAuditEvidenceReference' => $plan->mandatoryAuditEvidenceReference,
            'revalidatedEvidenceReferences' => $plan->revalidationEvidenceReferences,
            'revalidatedTargetVersion' => $plan->expectedTargetVersion,
            'currentAuthorityVerified' => true,
            'targetVersionCurrent' => true,
            'retentionAndLawfulPurposeVerified' => true,
            'preservationCoverageClear' => true,
            'dependenciesClear' => true,
            'archiveStillVerified' => true,
            'offboardingWindowStillCompleted' => $plan->closureRelated ? true : null,
            'removalConfirmed' => true,
            'outcomeEvidenceReference' => 'evidence:copy-removal-1',
            'occurredAt' => new DateTimeImmutable('2026-01-02T00:00:00Z'),
        ], $changes);

        return new OperationalCopyRemovalOutcomeEvidence(...array_values($values));
    }
}
