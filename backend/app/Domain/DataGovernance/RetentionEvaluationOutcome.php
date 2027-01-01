<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Read-only evaluation outcomes from Group 13; none authorizes disposal. */
enum RetentionEvaluationOutcome: string
{
    case NotDue = 'not_due';
    case ReviewDue = 'review_due';
    case EligibleForFurtherEvaluation = 'eligible_for_further_evaluation';
    case PreservationRestricted = 'preservation_restricted';
    case Indeterminate = 'indeterminate';
    case PolicyConflict = 'policy_conflict';
}
