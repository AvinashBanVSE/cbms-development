<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/** Logical scope identifiers only; never a provider locator or physical path. */
final readonly class GovernanceWorkScope
{
    public function __construct(
        public string $context,
        public string $stableId,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $context) !== 1
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $stableId) !== 1) {
            throw new InvalidArgumentException('Governance work scope unavailable.');
        }
    }

    public function key(): string
    {
        return $this->context.':'.$this->stableId;
    }
}
