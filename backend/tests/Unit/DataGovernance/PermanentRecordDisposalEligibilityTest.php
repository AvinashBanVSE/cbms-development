<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\PermanentRecordDisposalEligibility;
use App\Application\DataGovernance\PermanentRecordDisposalWorkRegistration;
use App\Domain\DataGovernance\ControlledGovernanceWorkState;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PermanentRecordDisposalEligibilityTest extends TestCase
{
    public function test_complete_existing_gates_produce_an_exact_read_only_pending_selection(): void
    {
        $operationId = CanonicalIdentifier::generate();
        $plan = PermanentRecordDisposalEligibility::prepare(
            $operationId,
            new GovernanceWorkScope('organization', 'org-1'),
            'record:target-1',
            4,
            $this->purpose(),
            'reason:approved-cleanup',
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['storage-copy:primary-v4', 'backup-copy:retained-v2'],
            ['dependency:legal-hold-clearance'],
            1,
            4096,
            ['policy-version:retention-3'],
            ['evidence:authority-1', 'evidence:copy-inventory-1'],
            'audit:disposal-preview-1',
            new DateTimeImmutable('2026-01-05T00:00:00Z'),
            $this->completeEvidence(),
        );

        $work = PermanentRecordDisposalWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $plan, 'authority:disposal-operation-1',
        );

        self::assertSame(GovernanceWorkKind::PermanentDisposal, $work->kind);
        self::assertSame(ControlledGovernanceWorkState::Pending, $work->initialState());
        self::assertSame($operationId, $work->logicalOperationId);
        self::assertSame('organization:org-1', $work->sourceScope->key());
        self::assertNull($work->targetScope);
        self::assertSame($plan->sourceCutoff, $work->sourceCutoff);
        self::assertSame(['backup-copy:retained-v2', 'storage-copy:primary-v4'], $plan->copyInventoryReferences);
        self::assertSame(['dependency:legal-hold-clearance'], $plan->dependencyReferences);
        self::assertSame(1, $plan->estimatedRecordCount);
        self::assertSame(4096, $plan->estimatedBytes);
        self::assertContains('target:record:target-1', $work->versionReferences);
        self::assertContains('target_version:4', $work->versionReferences);
        self::assertContains('copy_inventory:'.hash('sha256', json_encode(
            ['backup-copy:retained-v2', 'storage-copy:primary-v4'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES,
        )), $work->versionReferences);
        self::assertContains('copy:storage-copy:primary-v4', $work->versionReferences);
        self::assertContains('dependency:dependency:legal-hold-clearance', $work->versionReferences);
        self::assertContains('estimated_records:1', $work->versionReferences);
        self::assertContains('estimated_bytes:4096', $work->versionReferences);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $work->selectionFingerprint);
    }

    public function test_every_existing_shared_disposal_gate_fails_closed_when_false_null_or_missing(): void
    {
        foreach (array_keys($this->completeEvidence()) as $gate) {
            foreach ([false, null] as $result) {
                $evidence = $this->completeEvidence();
                $evidence[$gate] = $result;
                $this->assertIneligible($evidence);
            }

            $evidence = $this->completeEvidence();
            unset($evidence[$gate]);
            $this->assertIneligible($evidence);
        }
    }

    public function test_unregistered_context_or_non_disposable_purpose_is_rejected(): void
    {
        try {
            PermanentRecordDisposalEligibility::prepare(
                CanonicalIdentifier::generate(), new GovernanceWorkScope('unit', 'unit-1'), 'record:target-1', 1,
                $this->purpose(), 'reason:cleanup', new DateTimeImmutable('2026-01-01T00:00:00Z'),
                ['copy:primary-v1'], [], 1, 50, ['policy-version:retention-3'], ['evidence:revalidation-1'],
                'audit:disposal-preview-1', new DateTimeImmutable('2026-01-02T00:00:00Z'), $this->completeEvidence(),
            );
            self::fail('A purpose outside its registered context was eligible for disposal.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Permanent record disposal is not eligible.', $exception->getMessage());
        }

        try {
            PermanentRecordDisposalEligibility::prepare(
                CanonicalIdentifier::generate(), new GovernanceWorkScope('organization', 'org-1'), 'record:target-1', 1,
                $this->purpose(disposalEligible: false), 'reason:cleanup', new DateTimeImmutable('2026-01-01T00:00:00Z'),
                ['copy:primary-v1'], [], 1, 50, ['policy-version:retention-3'], ['evidence:revalidation-1'],
                'audit:disposal-preview-1', new DateTimeImmutable('2026-01-02T00:00:00Z'), $this->completeEvidence(),
            );
            self::fail('A registered non-disposable purpose became eligible for disposal.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Permanent record disposal is not eligible.', $exception->getMessage());
        }
    }

    public function test_disposal_evidence_map_must_contain_only_boolean_or_unresolved_gate_values(): void
    {
        $evidence = $this->completeEvidence();
        $evidence['retention_complete'] = 'yes';
        $this->assertIneligible($evidence);
    }

    public function test_source_cutoff_cannot_follow_the_evaluation_time(): void
    {
        try {
            PermanentRecordDisposalEligibility::prepare(
                CanonicalIdentifier::generate(), new GovernanceWorkScope('organization', 'org-1'), 'record:target-1', 1,
                $this->purpose(), 'reason:cleanup', new DateTimeImmutable('2026-01-03T00:00:00Z'),
                ['copy:primary-v1'], [], 1, 50, ['policy-version:retention-3'], ['evidence:revalidation-1'],
                'audit:disposal-preview-1', new DateTimeImmutable('2026-01-02T00:00:00Z'), $this->completeEvidence(),
            );
            self::fail('Disposal plan with a future source cutoff was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Permanent record disposal plan is unavailable.', $exception->getMessage());
        }
    }

    /** @param array<string, mixed> $evidence */
    private function assertIneligible(array $evidence): void
    {
        try {
            PermanentRecordDisposalEligibility::prepare(
                CanonicalIdentifier::generate(), new GovernanceWorkScope('organization', 'org-1'), 'record:target-1', 1,
                $this->purpose(), 'reason:cleanup', new DateTimeImmutable('2026-01-01T00:00:00Z'),
                ['copy:primary-v1'], [], 1, 50, ['policy-version:retention-3'], ['evidence:revalidation-1'],
                'audit:disposal-preview-1', new DateTimeImmutable('2026-01-02T00:00:00Z'), $evidence,
            );
            self::fail('Incomplete disposal evidence was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Permanent record disposal is not eligible.', $exception->getMessage());
        }
    }

    /** @return array<string, bool|null> */
    private function completeEvidence(): array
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

    private function purpose(bool $disposalEligible = true): RecordPurpose
    {
        return new RecordPurpose(
            'audit.event', 4, 'Audit', 'Group 13', 'retention', 'sensitive', false,
            ['organization'], 'created', 'registered.audit.policy', disposalEligible: $disposalEligible,
        );
    }
}
