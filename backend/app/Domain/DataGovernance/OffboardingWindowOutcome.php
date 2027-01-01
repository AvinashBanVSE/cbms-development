<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum OffboardingWindowOutcome: string
{
    case NotElapsed = 'not_elapsed';
    case CompletedForFurtherEvaluation = 'completed_for_further_evaluation';
    case AccessUnavailable = 'access_unavailable';
    case PackageUnverified = 'package_unverified';
}
