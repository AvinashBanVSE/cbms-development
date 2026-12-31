<?php

declare(strict_types=1);

namespace App\Domain\Hostname;

/** The ten approved custom-hostname mapping lifecycle states. */
enum HostnameMappingState: string
{
    case PendingVerification = 'PENDING_VERIFICATION';
    case Verified = 'VERIFIED';
    case PendingRouting = 'PENDING_ROUTING';
    case PendingTls = 'PENDING_TLS';
    case Ready = 'READY';
    case Active = 'ACTIVE';
    case Suspended = 'SUSPENDED';
    case Failed = 'FAILED';
    case Releasing = 'RELEASING';
    case Released = 'RELEASED';

    public function isServing(): bool
    {
        return $this === self::Active;
    }

    public function isTerminal(): bool
    {
        return $this === self::Released;
    }
}
