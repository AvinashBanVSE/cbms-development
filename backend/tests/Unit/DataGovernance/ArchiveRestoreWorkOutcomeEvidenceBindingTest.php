<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ArchiveRestoreWorkOutcomeEvidenceBinding;
use App\Application\DataGovernance\ArchiveRestoreWorkRegistration;
use App\Domain\DataGovernance\ArchiveRestorePublicationPlan;
use App\Domain\DataGovernance\ArchiveRestoreWorkOutcomeEvidence;
use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ArchiveRestoreWorkOutcomeEvidenceBindingTest extends TestCase
{
    public function test_actual_restore_outcome_binds_to_exact_registered_work(): void
    {
        $plan = $this->plan();
        $work = ArchiveRestoreWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan,
            new GovernanceWorkScope('organization', 'current'),
            'restore_authority:proof-1',
        );

        $outcome = $this->outcome($plan);
        ArchiveRestoreWorkOutcomeEvidenceBinding::assertMatches($work, $plan, $outcome);
        self::assertSame($plan->mandatoryAuditEvidenceReference, $outcome->mandatoryAuditEvidenceReference);
        self::assertContains($plan->mandatoryAuditEvidenceReference, $work->versionReferences);
    }

    public function test_changed_source_target_or_operation_outcome_cannot_complete_the_work(): void
    {
        $plan = $this->plan();
        $work = ArchiveRestoreWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan,
            new GovernanceWorkScope('organization', 'current'),
            'restore_authority:proof-1',
        );

        foreach ([
            ['sourceArchiveVersion' => $plan->sourceArchiveVersion + 1],
            ['destinationContext' => 'organization:other'],
            ['targetState' => 'suspended'],
            ['operationId' => CanonicalIdentifier::generate()],
            ['purpose' => 'different purpose'],
            ['mandatoryAuditEvidenceReference' => 'audit:another-restore'],
        ] as $changes) {
            try {
                ArchiveRestoreWorkOutcomeEvidenceBinding::assertMatches($work, $plan, $this->outcome($plan, $changes));
                self::fail('Outcome for a changed restore selection was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Archive restore outcome evidence does not match registered work.', $exception->getMessage());
            }
        }

        $tamperedWork = new ControlledGovernanceWork(
            $work->workId,
            $work->logicalOperationId,
            $work->kind,
            $work->sourceScope,
            $work->targetScope,
            hash('sha256', 'different restore selection'),
            $work->authorityEvidenceReference,
            $work->versionReferences,
            $work->sourceCutoff,
            $work->dueAt,
            $work->expiresAt,
        );
        try {
            ArchiveRestoreWorkOutcomeEvidenceBinding::assertMatches($tamperedWork, $plan, $this->outcome($plan));
            self::fail('Outcome for work with a changed registered restore selection was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive restore outcome evidence does not match registered work.', $exception->getMessage());
        }
    }

    public function test_outcome_before_source_cutoff_is_rejected(): void
    {
        $plan = $this->plan();
        $work = ArchiveRestoreWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan,
            new GovernanceWorkScope('organization', 'current'),
            'restore_authority:proof-1',
        );

        try {
            ArchiveRestoreWorkOutcomeEvidenceBinding::assertMatches(
                $work,
                $plan,
                $this->outcome($plan, ['occurredAt' => new DateTimeImmutable('2025-12-31T23:59:59Z')]),
            );
            self::fail('Outcome predating the source cutoff was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive restore outcome evidence does not match registered work.', $exception->getMessage());
        }
    }

    public function test_outcome_requires_the_qualified_destination_context(): void
    {
        $plan = $this->plan();

        try {
            $this->outcome($plan, ['destinationContext' => 'organization']);
            self::fail('An unqualified restore destination was accepted as outcome evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive restore outcome evidence is unavailable.', $exception->getMessage());
        }

        try {
            $this->outcome($plan, ['mandatoryAuditEvidenceReference' => 'unsafe audit reference']);
            self::fail('Restore outcome with an unsafe mandatory audit reference was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Archive restore outcome evidence is unavailable.', $exception->getMessage());
        }
    }

    private function plan(): ArchiveRestorePublicationPlan
    {
        return new ArchiveRestorePublicationPlan(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 2, str_repeat('a', 64),
            'business', 'organization', new DateTimeImmutable('2026-01-01T00:00:00Z'),
            'organization:current', 'recovery', 'record:exact', 'active', 7,
            'evidence:restore-publication-1', 'audit:restore-publication-1', true, true,
        );
    }

    /** @param array<string, mixed> $changes */
    private function outcome(ArchiveRestorePublicationPlan $plan, array $changes = []): ArchiveRestoreWorkOutcomeEvidence
    {
        $values = array_replace([
            'operationId' => $plan->operationId,
            'archiveId' => $plan->archiveId,
            'sourceArchiveVersion' => $plan->sourceArchiveVersion,
            'sourceManifestFingerprint' => $plan->sourceManifestFingerprint,
            'destinationContext' => $plan->destinationContext,
            'purpose' => $plan->purpose,
            'targetIdentity' => $plan->targetIdentity,
            'targetState' => $plan->targetState,
            'targetVersion' => $plan->targetVersion,
            'outcomeEvidenceReference' => 'outcome:restore-1',
            'mandatoryAuditEvidenceReference' => $plan->mandatoryAuditEvidenceReference,
            'occurredAt' => new DateTimeImmutable('2026-01-02T00:00:00Z'),
        ], $changes);

        return new ArchiveRestoreWorkOutcomeEvidence(...array_values($values));
    }
}
