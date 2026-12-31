<?php

declare(strict_types=1);

namespace App\Domain\BusinessRelationships;

/** The seven approved Distributor–Shop mapping lifecycle states. */
enum BusinessMappingState: string
{
    case Pending = 'Pending';
    case Active = 'Active';
    case Rejected = 'Rejected';
    case Withdrawn = 'Withdrawn';
    case Expired = 'Expired';
    case Deactivated = 'Deactivated';
    case Terminated = 'Terminated';

    public function blocksNewRequest(): bool
    {
        return in_array($this, [self::Pending, self::Active, self::Deactivated], true);
    }

    public function isFinal(): bool
    {
        return in_array($this, [self::Rejected, self::Withdrawn, self::Expired, self::Terminated], true);
    }
}
