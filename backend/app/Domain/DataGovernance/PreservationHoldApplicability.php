<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Result of checking one current hold against an exact registered target scope. */
enum PreservationHoldApplicability: string
{
    case Applicable = 'applicable';
    case NotApplicable = 'not_applicable';
    case Unresolved = 'unresolved';
}
