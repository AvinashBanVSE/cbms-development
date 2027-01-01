<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\PermanentRecordDisposalImpactPreview;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class PermanentRecordDisposalImpactPreviewTest extends TestCase
{
    public function test_eligible_preview_binds_exact_inventory_dependencies_and_policy_versions_without_work_registration(): void
    {
        $preview = $this->assess();

        self::assertTrue($preview->allGatesClear);
        self::assertSame([], $preview->blockedGateKeys);
        self::assertSame(['backup-copy:retained-v2', 'storage-copy:primary-v4'], $preview->copyInventoryReferences);
        self::assertSame(['dependency:linked-case'], $preview->dependencyReferences);
        self::assertSame(['hold-version:clearance-2'], $preview->applicableHoldVersionReferences);
        self::assertSame(2, $preview->estimatedRecordCount);
        self::assertSame(4096, $preview->estimatedBytes);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $preview->fingerprint());
    }

    public function test_blocked_preview_preserves_unresolved_facts_and_reports_all_blocking_gate_keys(): void
    {
        $gates = $this->completeEvidence();
        $gates['hold_absent'] = false;
        $gates['dependencies_clear'] = null;
        unset($gates['copy_scope_verified']);

        $preview = $this->assess(
            gates: $gates,
            targetVersion: null,
            copies: [],
            estimatedRecordCount: null,
            estimatedBytes: null,
            policies: [],
        );

        self::assertFalse($preview->allGatesClear);
        self::assertNull($preview->expectedTargetVersion);
        self::assertNull($preview->estimatedRecordCount);
        self::assertNull($preview->estimatedBytes);
        self::assertSame([], $preview->copyInventoryReferences);
        self::assertSame(['copy_scope_verified' => null], array_intersect_key(
            $preview->gateEvidence,
            ['copy_scope_verified' => true],
        ));
        self::assertSame([
            'hold_absent', 'dependencies_clear', 'copy_scope_verified', 'target_version_reference', 'policy_version_references',
        ], $preview->blockedGateKeys);
    }

    public function test_preview_fingerprint_changes_when_any_impact_fact_changes(): void
    {
        $baseline = $this->assess();
        $changed = $this->assess(copies: ['storage-copy:primary-v4']);

        self::assertNotSame($baseline->fingerprint(), $changed->fingerprint());
        self::assertNotSame($baseline->copyInventoryFingerprint, $changed->copyInventoryFingerprint);
    }

    public function test_wrong_context_unknown_gate_and_malformed_references_are_rejected(): void
    {
        foreach ([
            fn () => $this->assess(scope: new GovernanceWorkScope('unit', 'unit-1')),
            fn () => $this->assess(gates: [...$this->completeEvidence(), 'unregistered_gate' => true]),
            fn () => $this->assess(copies: ['not-a-reference']),
        ] as $attempt) {
            try {
                $attempt();
                self::fail('Invalid impact preview input was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_non_disposable_registered_purpose_is_reported_as_blocked(): void
    {
        $preview = $this->assess(purpose: $this->purpose(disposalEligible: false));

        self::assertFalse($preview->allGatesClear);
        self::assertSame(['registered_purpose'], $preview->blockedGateKeys);
    }

    public function test_preview_disclosure_requires_its_own_current_authority_boundary(): void
    {
        try {
            PermanentRecordDisposalImpactPreview::assess(
                CanonicalIdentifier::generate(), false, new GovernanceWorkScope('organization', 'org-1'),
                'record:target-1', 4, $this->purpose(), 'reason:approved-cleanup',
                ['storage-copy:primary-v4'], [], 1, 100, ['policy-version:retention-3'], [], [],
                'audit:disposal-preview-1', new DateTimeImmutable('2026-01-05T00:00:00Z'), $this->completeEvidence(),
            );
            self::fail('Unauthorized preview disclosure was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Permanent record disposal impact preview is not authorized for disclosure.', $exception->getMessage());
        }
    }

    /** @param list<string>|null $copies @param array<string, bool|null>|null $gates @param list<string>|null $policies */
    private function assess(
        ?array $gates = null,
        ?int $targetVersion = 4,
        ?array $copies = null,
        ?int $estimatedRecordCount = 2,
        ?int $estimatedBytes = 4096,
        ?array $policies = null,
        ?GovernanceWorkScope $scope = null,
        ?RecordPurpose $purpose = null,
    ): PermanentRecordDisposalImpactPreview {
        return PermanentRecordDisposalImpactPreview::assess(
            CanonicalIdentifier::generate(),
            true,
            $scope ?? new GovernanceWorkScope('organization', 'org-1'),
            'record:target-1',
            $targetVersion,
            $purpose ?? $this->purpose(),
            'reason:approved-cleanup',
            $copies ?? ['storage-copy:primary-v4', 'backup-copy:retained-v2'],
            ['dependency:linked-case'],
            $estimatedRecordCount,
            $estimatedBytes,
            $policies ?? ['policy-version:retention-3'],
            ['hold-version:clearance-2'],
            ['evidence:authority-1', 'evidence:inventory-1'],
            'audit:disposal-preview-1',
            new DateTimeImmutable('2026-01-05T00:00:00Z'),
            $gates ?? $this->completeEvidence(),
        );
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
