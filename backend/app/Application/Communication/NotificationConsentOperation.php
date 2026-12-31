<?php

declare(strict_types=1);

namespace App\Application\Communication;

enum NotificationConsentOperation: string
{
    case Granted = 'granted';
    case Withdrawn = 'withdrawn';
}
