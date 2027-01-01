<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Effective preservation holds have one initial state and a terminal release. */
enum PreservationHoldState: string
{
    case Active = 'active';
    case Released = 'released';
}
