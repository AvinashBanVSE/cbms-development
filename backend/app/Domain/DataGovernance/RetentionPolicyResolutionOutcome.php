<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Read-only applicability outcomes; none authorizes disposal. */
enum RetentionPolicyResolutionOutcome: string
{
    case NoMatch = 'no_match';
    case Resolved = 'resolved';
    case PolicyConflict = 'policy_conflict';
    case Indeterminate = 'indeterminate';
}
