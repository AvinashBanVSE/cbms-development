<?php

declare(strict_types=1);

namespace App\Application\Support;

interface SupportTicketRoutingResolver
{
    public function resolve(
        string $requesterReference,
        string $accountContextReference,
        string $scopeReference,
        string $affectedEntityReference,
    ): SupportTicketRoutingEvidence;
}
