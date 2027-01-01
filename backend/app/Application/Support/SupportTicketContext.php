<?php

declare(strict_types=1);

namespace App\Application\Support;

/** Registered ticket purposes share one lifecycle while retaining distinct routing contexts. */
enum SupportTicketContext: string
{
    case Customer = 'customer';
    case Provider = 'provider';
    case PlatformInternal = 'platform_internal';
}
