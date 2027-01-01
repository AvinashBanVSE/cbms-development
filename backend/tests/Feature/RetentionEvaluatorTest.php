<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\DataGovernance\PreservationHoldCoverage;
use App\Domain\DataGovernance\RetentionAnchor;
use App\Domain\DataGovernance\RetentionEvaluationEvidence;
use App\Domain\DataGovernance\RetentionEvaluationOutcome;
use App\Domain\DataGovernance\RetentionEvaluator;
use App\Domain\DataGovernance\RetentionMode;
use App\Domain\DataGovernance\RetentionPeriod;
use App\Domain\DataGovernance\RetentionPolicyDefinition;
use App\Domain\DataGovernance\RetentionTimeUnit;
use App\Shared\Identity\CanonicalIdentifier;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RetentionEvaluatorTest extends TestCase
{
    #[Test]
    public function policy_conflict_is_reported_without_resolving_it_by_retaining_or_deleting(): void
    {
        $evidence = $this->evidence(policyResolved: false, policyConflict: true, retentionComplete: null);

        self::assertSame(RetentionEvaluationOutcome::PolicyConflict, RetentionEvaluator::evaluate($evidence));
    }

    #[Test]
    public function active_preservation_restriction_blocks_further_disposal_evaluation(): void
    {
        $evidence = $this->evidence(holdCoverage: PreservationHoldCoverage::Restricted, dependenciesResolved: null);

        self::assertSame(RetentionEvaluationOutcome::PreservationRestricted, RetentionEvaluator::evaluate($evidence));
    }

    #[Test]
    public function missing_or_unresolved_policy_facts_remain_indeterminate(): void
    {
        $evidence = $this->evidence(policyResolved: null);

        self::assertSame(RetentionEvaluationOutcome::Indeterminate, RetentionEvaluator::evaluate($evidence));
    }

    #[Test]
    public function incomplete_hold_coverage_remains_indeterminate(): void
    {
        $evidence = $this->evidence(holdCoverage: PreservationHoldCoverage::Indeterminate);

        self::assertSame(RetentionEvaluationOutcome::Indeterminate, RetentionEvaluator::evaluate($evidence));
    }

    #[Test]
    public function missing_preservation_and_lifecycle_facts_remain_indeterminate(): void
    {
        foreach ([
            $this->evidence(policyConflict: null),
            $this->evidence(otherPreservationClear: null),
            $this->evidence(reviewDue: null),
            $this->evidence(retentionComplete: null),
            $this->evidence(purposeEnded: null),
        ] as $evidence) {
            self::assertSame(RetentionEvaluationOutcome::Indeterminate, RetentionEvaluator::evaluate($evidence));
        }
    }

    #[Test]
    public function an_independent_preservation_restriction_blocks_disposal_evaluation(): void
    {
        $evidence = $this->evidence(otherPreservationClear: false);

        self::assertSame(RetentionEvaluationOutcome::PreservationRestricted, RetentionEvaluator::evaluate($evidence));
    }

    #[Test]
    public function a_due_review_is_not_a_disposal_decision(): void
    {
        $evidence = $this->evidence(reviewDue: true, retentionComplete: false);

        self::assertSame(RetentionEvaluationOutcome::ReviewDue, RetentionEvaluator::evaluate($evidence));
    }

    #[Test]
    public function incomplete_retention_or_an_active_purpose_is_not_due(): void
    {
        $incompleteRetention = $this->evidence(retentionComplete: false);
        $activePurpose = $this->evidence(purposeEnded: false);

        self::assertSame(RetentionEvaluationOutcome::NotDue, RetentionEvaluator::evaluate($incompleteRetention));
        self::assertSame(RetentionEvaluationOutcome::NotDue, RetentionEvaluator::evaluate($activePurpose));
    }

    #[Test]
    public function unresolved_dependencies_do_not_become_disposal_eligibility(): void
    {
        $evidence = $this->evidence(dependenciesResolved: false);

        self::assertSame(RetentionEvaluationOutcome::Indeterminate, RetentionEvaluator::evaluate($evidence));

        $unknownDependencies = $this->evidence(dependenciesResolved: null);

        self::assertSame(RetentionEvaluationOutcome::Indeterminate, RetentionEvaluator::evaluate($unknownDependencies));
    }

    #[Test]
    public function complete_verified_facts_only_allow_further_disposal_evaluation(): void
    {
        $evidence = $this->evidence();

        self::assertSame(
            RetentionEvaluationOutcome::EligibleForFurtherEvaluation,
            RetentionEvaluator::evaluate($evidence),
        );
    }

    #[Test]
    public function record_scoped_evaluation_rejects_evidence_from_another_context(): void
    {
        self::assertSame(
            RetentionEvaluationOutcome::Indeterminate,
            RetentionEvaluator::evaluateForRecord(
                'context:other', 'audit.events', [$this->definition()], $this->evidence(),
            ),
        );
    }

    private function evidence(
        ?bool $policyResolved = true,
        ?bool $policyConflict = false,
        ?PreservationHoldCoverage $holdCoverage = PreservationHoldCoverage::Clear,
        ?bool $otherPreservationClear = true,
        ?bool $reviewDue = false,
        ?bool $retentionComplete = true,
        ?bool $purposeEnded = true,
        ?bool $dependenciesResolved = true,
    ): RetentionEvaluationEvidence {
        return new RetentionEvaluationEvidence(
            'context:foundation',
            'audit.events',
            $policyResolved,
            $policyConflict,
            $holdCoverage,
            $otherPreservationClear,
            $reviewDue,
            $retentionComplete,
            $purposeEnded,
            $dependenciesResolved,
        );
    }

    private function definition(): RetentionPolicyDefinition
    {
        return new RetentionPolicyDefinition(
            CanonicalIdentifier::generate(), 'foundation', 'audit_events', 'purpose:audit', ['audit.events'],
            'context:foundation', 'authority:main_portal', RetentionAnchor::CreationOrRecording, null,
            RetentionMode::Finite, new RetentionPeriod(1, RetentionTimeUnit::ElapsedDays), null,
            null, null, null, null, ['instrument:audit-retention'], 'action:governed_review', ['policy-version:1'],
        );
    }
}
