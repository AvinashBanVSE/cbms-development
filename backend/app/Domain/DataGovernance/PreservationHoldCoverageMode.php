<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum PreservationHoldCoverageMode: string
{
    case FixedMembership = 'fixed_membership';
    case RegisteredDynamic = 'registered_dynamic';
}
