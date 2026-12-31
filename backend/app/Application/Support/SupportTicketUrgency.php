<?php

declare(strict_types=1);

namespace App\Application\Support;

enum SupportTicketUrgency: string
{
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
}
