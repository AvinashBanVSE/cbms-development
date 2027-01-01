<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Distinct retention semantics from Group 13 13.04.R04. */
enum RetentionMode: string
{
    case Finite = 'finite';
    case BusinessContextLifetime = 'business_context_lifetime';
    case ActivePurposeOrDependency = 'active_purpose_or_dependency';
    case ExceptionalIndefinite = 'exceptional_indefinite';
}
