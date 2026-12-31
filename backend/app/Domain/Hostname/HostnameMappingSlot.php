<?php

declare(strict_types=1);

namespace App\Domain\Hostname;

enum HostnameMappingSlot: string
{
    case Primary = 'primary';
    case ReplacementCandidate = 'replacement_candidate';
}
