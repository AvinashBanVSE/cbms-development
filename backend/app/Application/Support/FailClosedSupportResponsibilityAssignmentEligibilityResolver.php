<?php

declare(strict_types=1);

namespace App\Application\Support;

use InvalidArgumentException;

/** Explicit deny fallback when current desk, queue or agent authority is not available. */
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
