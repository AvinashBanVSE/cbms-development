<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/** A duration with an explicit elapsed or calendar unit; it does not calculate deadlines. */
final readonly class RetentionPeriod
{
    public function __construct(
        public int $amount,
        public RetentionTimeUnit $unit,
    ) {
        if ($amount < 0) {
            throw new InvalidArgumentException('Retention period is unavailable.');
        }
    }
}
