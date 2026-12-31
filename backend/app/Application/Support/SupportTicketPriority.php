<?php

declare(strict_types=1);

namespace App\Application\Support;

enum SupportTicketPriority: string
{
    case P1 = 'p1';
    case P2 = 'p2';
    case P3 = 'p3';
    case P4 = 'p4';
}
