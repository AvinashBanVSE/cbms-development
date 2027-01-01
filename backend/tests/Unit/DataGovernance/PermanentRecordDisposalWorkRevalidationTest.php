<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\PermanentRecordDisposalEligibility;
use App\Application\DataGovernance\PermanentRecordDisposalPlan;
use App\Application\DataGovernance\PermanentRecordDisposalWorkRegistration;
use App\Application\DataGovernance\PermanentRecordDisposalWorkRevalidation;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PermanentRecordDisposalWorkRevalidationTest extends TestCase
{
    public function test_refreshed_evaluation_evidence_can_revalidate_the_same_approved_selection(): void
    {
        $operationId = CanonicalIdentifier::generate();
        $approved = $this->plan($operationId);
        $revalidated = $this->plan(
            $operationId,
            revalidationEvidence: ['evidence:authority-refresh-2', 'evidence:inventory-refresh-2'],
            evaluatedAt: new DateTimeImmutable('2026-01-06T00:00:00Z'),
        );
        $work = PermanentRecordDisposalWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $approved, 'authority:approval-1',
        );

        self::assertNotSame($approved->fingerprint(), $revalidated->fingerprint());
        self::assertSame($approved->selectionFingerprint(), $revalidated->selectionFingerprint());
        self::assertTrue(PermanentRecordDisposalWorkRevalidation::matchesApprovedSelection(
            $work, $revalidated, 'authority:approval-1',
        ));
    }

    public function test_changed_target_version_copy_inventory_or_policy_versions_require_new_work(): void
    {
        $operationId = CanonicalIdentifier::generate();
        $approved = $this->plan($operationId);
        $work = PermanentRecordDisposalWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $approved, 'authority:approval-1',
        );

        foreach ([
            $this->plan($operationId, targetVersion: 5),
            $this->plan($operationId, copies: ['backup-copy:retained-v2']),
            $this->plan($operationId, policyVersions: ['policy-version:retention-4']),
        ] as $changedSelection) {
            self::assertFalse(PermanentRecordDisposalWorkRevalidation::matchesApprovedSelection(
                $work, $changedSelection, 'authority:approval-1',
            ));
        }
    }

    public function test_changed_authority_evidence_or_operation_scope_does_not_match_approved_work(): void
    {
        $operationId = CanonicalIdentifier::generate();
        $approved = $this->plan($operationId);
        $work = PermanentRecordDisposalWorkRegistration::preparePending(
            CanonicalIdentifier::generate(), $approved, 'authority:approval-1',
        );

        self::assertFalse(PermanentRecordDisposalWorkRevalidation::matchesApprovedSelection(
            $work, $approved, 'authority:approval-2',
        ));
        self::assertFalse(PermanentRecordDisposalWorkRevalidation::matchesApprovedSelection(
            $work, $this->plan(CanonicalIdentifier::generate()), 'authority:approval-1',
        ));
        self::assertFalse(PermanentRecordDisposalWorkRevalidation::matchesApprovedSelection(
            $work,
            $this->plan($operationId, scope: new GovernanceWorkScope('organization', 'org-2')),
            'authority:approval-1',
        ));
    }

    /**
     * @param  list<string>  $copies
     * @param  list<string>  $policyVersions
     * @param  list<string>  $revalidationEvidence
     */
    private function plan(
        CanonicalIdentifier $operationId,
        int $targetVersion = 4,
        array $copies = ['storage-copy:primary-v4', 'backup-copy:retained-v2'],
        array $policyVersions = ['policy-version:retention-3'],
        array $revalidationEvidence = ['evidence:authority-1', 'evidence:inventory-1'],
        ?DateTimeImmutable $evaluatedAt = null,
        ?GovernanceWorkScope $scope = null,
    ): PermanentRecordDisposalPlan {
        return PermanentRecordDisposalEligibility::prepare(
            $operationId,
            $scope ?? new GovernanceWorkScope('organization', 'org-1'),
            'record:target-1',
            $targetVersion,
            new RecordPurpose(
                'audit.event', 4, 'Audit', 'Group 13', 'retention', 'sensitive', false,
                ['organization'], 'created', 'registered.audit.policy', disposalEligible: true,
            ),
            'reason:approved-cleanup',
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            $copies,
            ['dependency:linked-case'],
            2,
            4096,
            $policyVersions,
            $revalidationEvidence,
            'audit:disposal-review-1',
            $evaluatedAt ?? new DateTimeImmutable('2026-01-05T00:00:00Z'),
            [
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
            ],
        );
    }
}
