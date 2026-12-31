<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Execution\EventRegistry;

/** Exact durable-outbox payload contracts for source-owned Support events. */
final class SupportNotificationExecutionContracts
{
    public const TICKET_SUBMITTED = 'support.ticket.submitted';

    public static function register(EventRegistry $events): void
    {
        $events->register(self::TICKET_SUBMITTED, 'support', [
            'ticket_reference' => 'non_empty_string',
            'state' => [SupportTicketState::Submitted->value],
            'support_scope_reference' => 'non_empty_string',
        ]);
    }
}
