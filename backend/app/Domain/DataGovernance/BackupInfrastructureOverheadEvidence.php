<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Provider-side backup and replication measurements kept outside customer logical usage. */
final readonly class BackupInfrastructureOverheadEvidence
{
    public function __construct(
        public CanonicalIdentifier $measurementId,
        public string $measurementReference,
        public DateTimeImmutable $measuredAt,
        public ?int $backupStorageBytes,
        public ?int $replicationStorageBytes,
        public string $evidenceReference,
    ) {
        if (! self::isSafeRequiredReference($measurementReference)
            || ! self::isSafeRequiredReference($evidenceReference)
            || ($backupStorageBytes === null && $replicationStorageBytes === null)
            || ($backupStorageBytes !== null && $backupStorageBytes < 0)
            || ($replicationStorageBytes !== null && $replicationStorageBytes < 0)) {
            throw new InvalidArgumentException('Backup infrastructure overhead evidence is unavailable.');
        }
    }

    public function hasCompleteMeasurements(): bool
    {
        return $this->backupStorageBytes !== null && $this->replicationStorageBytes !== null;
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return trim($reference) !== '' && preg_match('/\p{Cc}/u', $reference) === 0;
    }
}
