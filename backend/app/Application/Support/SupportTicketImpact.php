<?php

declare(strict_types=1);

namespace App\Application\Support;

enum SupportTicketImpact: string
{
    case High = 'high';
    case Medium = 'medium';
    case Low = 'low';
}
