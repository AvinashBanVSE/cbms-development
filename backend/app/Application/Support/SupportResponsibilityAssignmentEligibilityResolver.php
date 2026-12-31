<?php

declare(strict_types=1);

namespace App\Application\Support;

/** Resolves current registered desk, queue and agent eligibility in the exact ticket context. */
interface SupportResponsibilityAssignmentEligibilityResolver
{
    /** @param array<string,string|int|null> $ticketSnapshot */
    public function resolve(
        array $ticketSnapshot,
        string $deskReference,
        string $queueReference,
        ?string $agentReference,
    ): SupportResponsibilityAssignmentEligibilityEvidence;
}
