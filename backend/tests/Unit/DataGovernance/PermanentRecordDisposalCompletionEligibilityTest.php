<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\PermanentRecordDisposalCompletionEligibility;
use App\Application\DataGovernance\PermanentRecordDisposalEligibility;
use App\Application\DataGovernance\PermanentRecordDisposalPlan;
use App\Domain\DataGovernance\DisposalCopyOutcomeEvidence;
use App\Domain\DataGovernance\DisposalOutcome;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\DataGovernance\RecordPurpose;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class PermanentRecordDisposalCompletionEligibilityTest extends TestCase
{
    public function test_completion_requires_one_verified_outcome_for_every_selected_copy(): void
    {
        $operationId = CanonicalIdentifier::generate();
        $plan = $this->plan($operationId);
        $verifiedCopies = [
            $this->outcome($operationId, 'storage-copy:primary-v4', DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE),
            $this->outcome($operationId, 'backup-copy:retained-v2', DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE),
        ];
        $onePending = [
            $verifiedCopies[0],
            $this->outcome($operationId, 'backup-copy:retained-v2', DisposalOutcome::BACKUP_RESIDUAL_PENDING),
        ];

        self::assertTrue(PermanentRecordDisposalCompletionEligibility::fullyVerified($plan, $verifiedCopies));
        self::assertFalse(PermanentRecordDisposalCompletionEligibility::fullyVerified($plan, [$verifiedCopies[0]]));
        self::assertFalse(PermanentRecordDisposalCompletionEligibility::fullyVerified($plan, $onePending));
    }

    public function test_duplicate_extra_wrong_target_or_wrong_version_outcomes_cannot_complete_selection(): void
    {
        $operationId = CanonicalIdentifier::generate();
        $plan = $this->plan($operationId);
        $first = $this->outcome($operationId, 'storage-copy:primary-v4', DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE);
        $second = $this->outcome($operationId, 'backup-copy:retained-v2', DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE);

        self::assertFalse(PermanentRecordDisposalCompletionEligibility::fullyVerified($plan, [$first, $first]));
        self::assertFalse(PermanentRecordDisposalCompletionEligibility::fullyVerified($plan, [
            $first,
            $this->outcome($operationId, 'storage-copy:unselected-v1', DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE),
        ]));
        self::assertFalse(PermanentRecordDisposalCompletionEligibility::fullyVerified($plan, [
            $first,
            $this->outcome($operationId, 'backup-copy:retained-v2', DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE, targetVersion: 5),
        ]));
        self::assertFalse(PermanentRecordDisposalCompletionEligibility::fullyVerified($plan, [
            $first,
            $this->outcome(CanonicalIdentifier::generate(), 'backup-copy:retained-v2', DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE),
        ]));
    }

    private function plan(CanonicalIdentifier $operationId): PermanentRecordDisposalPlan
    {
        return PermanentRecordDisposalEligibility::prepare(
            $operationId,
            new GovernanceWorkScope('organization', 'org-1'),
            'record:target-1',
            4,
            new RecordPurpose(
                'audit.event', 4, 'Audit', 'Group 13', 'retention', 'sensitive', false,
                ['organization'], 'created', 'registered.audit.policy', disposalEligible: true,
            ),
            'reason:approved-cleanup',
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            ['storage-copy:primary-v4', 'backup-copy:retained-v2'],
            ['dependency:linked-case'],
            2,
            4096,
            ['policy-version:retention-3'],
            ['evidence:revalidation-1'],
            'audit:disposal-review-1',
            new DateTimeImmutable('2026-01-05T00:00:00Z'),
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

    private function outcome(
        CanonicalIdentifier $operationId,
        string $copyReference,
        DisposalOutcome $outcome,
        int $targetVersion = 4,
    ): DisposalCopyOutcomeEvidence {
        return new DisposalCopyOutcomeEvidence(
            $operationId,
            'record:target-1',
            $targetVersion,
            $copyReference,
            'registered.secure-disposal',
            new DateTimeImmutable('2026-01-06T00:00:00Z'),
            new DateTimeImmutable('2026-01-06T01:00:00Z'),
            $outcome,
            'evidence:copy-outcome-1',
            $outcome === DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE ? 'evidence:verified-1' : null,
            $outcome === DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE
                ? new DateTimeImmutable('2026-01-06T00:30:00Z') : null,
        );
    }
}
