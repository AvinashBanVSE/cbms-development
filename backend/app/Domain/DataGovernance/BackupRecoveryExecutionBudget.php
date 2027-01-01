<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/** Caller-supplied internal infrastructure limits and current available resources. */
final readonly class BackupRecoveryExecutionBudget
{
    public function __construct(
        public int $maximumIoBytes,
        public int $availableIoBytes,
        public int $maximumCpuMilliseconds,
        public int $availableCpuMilliseconds,
        public bool $fairShareGranted,
        public bool $backpressureActive,
        public string $budgetEvidenceReference,
    ) {
        if (min($maximumIoBytes, $availableIoBytes, $maximumCpuMilliseconds, $availableCpuMilliseconds) < 0
            || trim($budgetEvidenceReference) === ''
            || preg_match('/\p{Cc}/u', $budgetEvidenceReference) !== 0) {
            throw new InvalidArgumentException('Backup recovery execution budget is unavailable.');
        }
    }
}
