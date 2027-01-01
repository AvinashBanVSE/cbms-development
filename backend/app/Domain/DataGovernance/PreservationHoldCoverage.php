<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Effective union result for current hold coverage of one target. */
enum PreservationHoldCoverage: string
{
    case Clear = 'clear';
    case Restricted = 'restricted';
    case Indeterminate = 'indeterminate';
}
