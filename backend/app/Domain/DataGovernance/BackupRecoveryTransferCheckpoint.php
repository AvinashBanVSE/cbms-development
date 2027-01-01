<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Opaque resumable-transfer position bound to one recovery operation and source backup. */
final readonly class BackupRecoveryTransferCheckpoint
{
    public function __construct(
        public CanonicalIdentifier $checkpointId,
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $manifestFingerprint,
        public string $providerCheckpointReference,
        public int $transferredBytes,
        public DateTimeImmutable $observedAt,
        public string $evidenceReference,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $manifestFingerprint) !== 1
            || $transferredBytes < 0
            || ! self::isSafeRequiredReference($providerCheckpointReference)
            || ! self::isSafeRequiredReference($evidenceReference)) {
            throw new InvalidArgumentException('Backup recovery transfer checkpoint is unavailable.');
        }
    }

    public function fingerprint(): string
    {
        return hash('sha256', json_encode([
            $this->checkpointId->value,
            $this->operationId->value,
            $this->backupId->value,
            $this->manifestFingerprint,
            $this->providerCheckpointReference,
            $this->transferredBytes,
            $this->observedAt->format('Y-m-d\\TH:i:s.uP'),
            $this->evidenceReference,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return trim($reference) !== '' && preg_match('/\p{Cc}/u', $reference) === 0;
    }
}
