<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum ControlledGovernanceWorkState: string
{
    case Pending = 'pending';
    case Running = 'running';
    case AwaitingVerification = 'awaiting_verification';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Failed = 'failed';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Completed, self::Cancelled, self::Expired, self::Failed], true);
    }
}
