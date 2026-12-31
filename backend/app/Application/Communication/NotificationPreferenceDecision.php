<?php

declare(strict_types=1);

namespace App\Application\Communication;

enum NotificationPreferenceDecision: string
{
    case NotConfigured = 'not_configured';
    case Allowed = 'allowed';
    case Disabled = 'disabled';
}
