<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/**
 * Composes current retention and preservation facts into the approved read-only outcomes.
 * Policy selection, date calculation, legal interpretation, authorization and disposal
 * execution remain with their owning contracts.
 *
 * Group 13: 13.04.R01, R05, R08, R14, R25, R28-R29; 13.05.R01.
 */
final class RetentionEvaluator
{
    /** @param array<array-key, mixed> $candidateDefinitions */
    public static function evaluateForRecord(
        string $contextReference,
        string $recordTypeId,
        array $candidateDefinitions,
        RetentionEvaluationEvidence $evidence,
    ): RetentionEvaluationOutcome {
        if (! $evidence->appliesTo($contextReference, $recordTypeId)) {
            return RetentionEvaluationOutcome::Indeterminate;
        }

        $resolution = RetentionPolicyApplicabilityResolver::resolve(
            $contextReference,
            $recordTypeId,
            $candidateDefinitions,
        );

        return match ($resolution->outcome) {
            RetentionPolicyResolutionOutcome::NoMatch,
            RetentionPolicyResolutionOutcome::Indeterminate => RetentionEvaluationOutcome::Indeterminate,
            RetentionPolicyResolutionOutcome::PolicyConflict => RetentionEvaluationOutcome::PolicyConflict,
            RetentionPolicyResolutionOutcome::Resolved => $evidence->appliesToResolvedPolicies($resolution)
                ? self::evaluate($evidence)
                : RetentionEvaluationOutcome::Indeterminate,
        };
    }

    public static function evaluate(RetentionEvaluationEvidence $evidence): RetentionEvaluationOutcome
    {
        if ($evidence->policyConflict === true) {
            return RetentionEvaluationOutcome::PolicyConflict;
        }

        if ($evidence->holdCoverage === PreservationHoldCoverage::Restricted
            || $evidence->otherPreservationClear === false) {
            return RetentionEvaluationOutcome::PreservationRestricted;
        }

        if ($evidence->policyResolved !== true || $evidence->policyConflict !== false
            || $evidence->holdCoverage !== PreservationHoldCoverage::Clear
            || $evidence->otherPreservationClear !== true || $evidence->reviewDue === null
            || $evidence->retentionComplete === null || $evidence->purposeEnded === null) {
            return RetentionEvaluationOutcome::Indeterminate;
        }

        if ($evidence->reviewDue) {
            return RetentionEvaluationOutcome::ReviewDue;
        }

        if (! $evidence->retentionComplete || ! $evidence->purposeEnded) {
            return RetentionEvaluationOutcome::NotDue;
        }

        if ($evidence->dependenciesResolved !== true) {
            return RetentionEvaluationOutcome::Indeterminate;
        }

        return RetentionEvaluationOutcome::EligibleForFurtherEvaluation;
    }
}
