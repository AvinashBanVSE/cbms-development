<?php

declare(strict_types=1);

namespace App\Application\Installation;

enum InstallationOwnerDeliveryReconciliationOutcome: string
{
    case Delivered = 'delivered';
    case NotDelivered = 'not_delivered';
    case Unknown = 'unknown';
}
