<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum PreservationHoldScopeChange: string
{
    case Narrowing = 'narrowing';
    case Broadening = 'broadening';
    case Other = 'other';
}
