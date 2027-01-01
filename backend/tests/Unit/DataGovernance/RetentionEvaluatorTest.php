<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\PreservationHoldCoverage;
use App\Domain\DataGovernance\RetentionAnchor;
use App\Domain\DataGovernance\RetentionEvaluationEvidence;
use App\Domain\DataGovernance\RetentionEvaluationOutcome;
use App\Domain\DataGovernance\RetentionEvaluator;
use App\Domain\DataGovernance\RetentionMode;
use App\Domain\DataGovernance\RetentionPeriod;
use App\Domain\DataGovernance\RetentionPolicyDefinition;
use App\Domain\DataGovernance\RetentionPolicyEffectiveVersionBinding;
use App\Domain\DataGovernance\RetentionPolicyResolution;
use App\Domain\DataGovernance\RetentionPolicyVersionState;
use App\Domain\DataGovernance\RetentionTimeUnit;
use App\Shared\Identity\CanonicalIdentifier;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
    public function applicability_conflicts_and_missing_policies_cannot_become_disposal_eligibility(): void
    {
        self::assertSame(
            RetentionEvaluationOutcome::PolicyConflict,
            RetentionEvaluator::evaluateForRecord(
                'context:foundation', 'audit.events', [$this->definition(), $this->definition()], $this->evidence(),
            ),
        );
        self::assertSame(
            RetentionEvaluationOutcome::Indeterminate,
            RetentionEvaluator::evaluateForRecord(
                'context:missing', 'audit.events', [$this->definition()], $this->evidence('context:missing'),
            ),
        );
        self::assertSame(
            RetentionEvaluationOutcome::Indeterminate,
            RetentionEvaluator::evaluateForRecord('malformed', 'audit.events', [], $this->evidence('context:malformed')),
        );
    }

    #[Test]
    public function resolved_applicability_still_requires_all_independent_evaluation_facts(): void
    {
        $definition = $this->definition();
        self::assertSame(
            RetentionEvaluationOutcome::EligibleForFurtherEvaluation,
            RetentionEvaluator::evaluateForRecord(
                'context:foundation', 'audit.events', [$definition],
                $this->evidence(
                    policyResolutionFingerprint: RetentionPolicyResolution::resolved([$definition])->fingerprint(),
                    effectivePolicyVersions: [$this->effectiveVersion($definition)],
                ),
            ),
        );
        self::assertSame(
            RetentionEvaluationOutcome::Indeterminate,
            RetentionEvaluator::evaluateForRecord(
                'context:foundation', 'audit.events', [$definition],
                $this->evidence(
                    dependenciesResolved: null,
                    policyResolutionFingerprint: RetentionPolicyResolution::resolved([$definition])->fingerprint(),
                    effectivePolicyVersions: [$this->effectiveVersion($definition)],
                ),
            ),
        );
        self::assertSame(
            RetentionEvaluationOutcome::Indeterminate,
            RetentionEvaluator::evaluateForRecord(
                'context:other', 'audit.events', [$this->definition()], $this->evidence(),
            ),
        );
    }

    #[Test]
    public function resolved_evaluation_evidence_must_bind_the_complete_independent_policy_set(): void
    {
        $first = $this->definition();
        $second = new RetentionPolicyDefinition(
            CanonicalIdentifier::generate(), 'legal', 'audit_events', 'purpose:legal_preservation', ['audit.events'],
            'context:foundation', 'authority:main_portal', RetentionAnchor::CreationOrRecording, null,
            RetentionMode::Finite, new RetentionPeriod(3, RetentionTimeUnit::CalendarYears), null,
            null, null, null, null, ['legal:instrument-1'], 'action:governed_review', ['policy-version:legal-1'],
        );
        $resolution = RetentionPolicyResolution::resolved([$first, $second]);
        $missingPolicyBinding = $this->evidence(policyResolutionFingerprint: $resolution->fingerprint());
        $partialPolicyBinding = $this->evidence(
            policyResolutionFingerprint: $resolution->fingerprint(),
            effectivePolicyVersions: [$this->effectiveVersion($first)],
        );
        $completePolicyBinding = $this->evidence(
            policyResolutionFingerprint: $resolution->fingerprint(),
            effectivePolicyVersions: [$this->effectiveVersion($first), $this->effectiveVersion($second, 'policy-version:legal-1')],
        );

        foreach ([$missingPolicyBinding, $partialPolicyBinding] as $evidence) {
            self::assertSame(
                RetentionEvaluationOutcome::Indeterminate,
                RetentionEvaluator::evaluateForRecord(
                    'context:foundation', 'audit.events', [$second, $first], $evidence,
                ),
            );
        }
        self::assertSame(
            RetentionEvaluationOutcome::EligibleForFurtherEvaluation,
            RetentionEvaluator::evaluateForRecord(
                'context:foundation', 'audit.events', [$second, $first], $completePolicyBinding,
            ),
        );

        foreach ([
            $this->effectiveVersion($first, state: RetentionPolicyVersionState::Draft),
            $this->effectiveVersion($first, effectiveNow: false),
        ] as $ineligibleFirstVersion) {
            self::assertSame(
                RetentionEvaluationOutcome::Indeterminate,
                RetentionEvaluator::evaluateForRecord(
                    'context:foundation',
                    'audit.events',
                    [$first, $second],
                    $this->evidence(
                        policyResolutionFingerprint: $resolution->fingerprint(),
                        effectivePolicyVersions: [
                            $ineligibleFirstVersion,
                            $this->effectiveVersion($second, 'policy-version:legal-1'),
                        ],
                    ),
                ),
            );
        }
    }

    #[Test]
    public function evaluation_evidence_requires_canonical_context_and_record_type_identifiers(): void
    {
        foreach ([
            ['malformed', 'audit.events'],
            ['context:foundation', 'Audit Events'],
        ] as [$contextReference, $recordTypeId]) {
            try {
                new RetentionEvaluationEvidence(
                    $contextReference,
                    $recordTypeId,
                    true,
                    false,
                    PreservationHoldCoverage::Clear,
                    true,
                    false,
                    true,
                    true,
                    true,
                );
                self::fail('Retention evidence with malformed scope was accepted.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('Retention evaluation evidence is unavailable.', $exception->getMessage());
            }
        }
    }

    private function evidence(
        string $contextReference = 'context:foundation',
        ?bool $policyResolved = true,
        ?bool $policyConflict = false,
        ?PreservationHoldCoverage $holdCoverage = PreservationHoldCoverage::Clear,
        ?bool $otherPreservationClear = true,
        ?bool $reviewDue = false,
        ?bool $retentionComplete = true,
        ?bool $purposeEnded = true,
        ?bool $dependenciesResolved = true,
        ?string $policyResolutionFingerprint = null,
        ?array $effectivePolicyVersions = null,
    ): RetentionEvaluationEvidence {
        return new RetentionEvaluationEvidence(
            $contextReference,
            'audit.events',
            $policyResolved,
            $policyConflict,
            $holdCoverage,
            $otherPreservationClear,
            $reviewDue,
            $retentionComplete,
            $purposeEnded,
            $dependenciesResolved,
            $policyResolutionFingerprint,
            $effectivePolicyVersions,
        );
    }

    private function effectiveVersion(
        RetentionPolicyDefinition $definition,
        string $versionReference = 'policy-version:1',
        RetentionPolicyVersionState $state = RetentionPolicyVersionState::Published,
        ?bool $effectiveNow = true,
    ): RetentionPolicyEffectiveVersionBinding {
        return new RetentionPolicyEffectiveVersionBinding(
            $definition->definitionId,
            $versionReference,
            $state,
            $effectiveNow,
            'selection:'.$definition->logicalKey(),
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
