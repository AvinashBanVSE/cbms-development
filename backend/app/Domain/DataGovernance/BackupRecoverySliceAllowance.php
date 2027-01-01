<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use InvalidArgumentException;

/** Internal I/O and CPU allowance for one bounded recovery slice. */
final readonly class BackupRecoverySliceAllowance
{
    public function __construct(
        public int $ioBytes,
        public int $cpuMilliseconds,
        public string $budgetEvidenceReference,
    ) {
        if ($ioBytes < 0
            || $cpuMilliseconds < 0
            || trim($budgetEvidenceReference) === ''
            || preg_match('/\p{Cc}/u', $budgetEvidenceReference) !== 0) {
            throw new InvalidArgumentException('Backup recovery slice allowance is unavailable.');
        }
    }

    public function isPaused(): bool
    {
        return $this->ioBytes === 0 || $this->cpuMilliseconds === 0;
    }
}
