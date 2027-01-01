<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Named policy period whose deadline is being calculated. */
enum RetentionPolicyBoundary: string
{
    case MinimumPreservation = 'minimum_preservation';
    case MaximumRetention = 'maximum_retention';
    case OperationalAvailability = 'operational_availability';
    case ExportAvailability = 'export_availability';
    case ReviewInterval = 'review_interval';
}
