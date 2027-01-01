<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Evidence-bound plan for one permitted recovery transfer slice; it performs no I/O. */
final readonly class BackupRecoveryTransferSlicePlan
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $manifestFingerprint,
        public string $providerCheckpointReference,
        public int $ioBytes,
        public int $cpuMilliseconds,
        public string $checkpointEvidenceReference,
        public string $budgetEvidenceReference,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $manifestFingerprint) !== 1
            || min($ioBytes, $cpuMilliseconds) < 0
            || ! self::isSafeReference($providerCheckpointReference)
            || ! self::isSafeReference($checkpointEvidenceReference)
            || ! self::isSafeReference($budgetEvidenceReference)) {
            throw new InvalidArgumentException('Backup recovery transfer slice plan is unavailable.');
        }
    }

    public function isPaused(): bool
    {
        return $this->ioBytes === 0 || $this->cpuMilliseconds === 0;
    }

    private static function isSafeReference(string $reference): bool
    {
        return trim($reference) !== '' && preg_match('/\p{Cc}/u', $reference) === 0;
    }
}
