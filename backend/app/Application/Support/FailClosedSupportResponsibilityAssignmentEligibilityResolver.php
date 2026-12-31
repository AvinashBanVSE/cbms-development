<?php

declare(strict_types=1);

namespace App\Application\Support;

use InvalidArgumentException;

/** Until a registered desk/queue and current agent authority source is integrated, assignment is denied. */
final class FailClosedSupportResponsibilityAssignmentEligibilityResolver implements SupportResponsibilityAssignmentEligibilityResolver
{
    public function resolve(
        array $ticketSnapshot,
        string $deskReference,
        string $queueReference,
        ?string $agentReference,
    ): SupportResponsibilityAssignmentEligibilityEvidence {
        throw new InvalidArgumentException('Support desk, queue or agent eligibility authority is unavailable.');
    }
}
