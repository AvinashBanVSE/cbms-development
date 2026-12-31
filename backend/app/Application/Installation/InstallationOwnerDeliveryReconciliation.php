<?php

declare(strict_types=1);

namespace App\Application\Installation;

use InvalidArgumentException;

final readonly class InstallationOwnerDeliveryReconciliation
{
    public function __construct(
        public InstallationOwnerDeliveryReconciliationOutcome $outcome,
        public string $evidenceReference,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $evidenceReference) !== 1) {
            throw new InvalidArgumentException('Owner delivery reconciliation evidence unavailable.');
        }
    }
}
