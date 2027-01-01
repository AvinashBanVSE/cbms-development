<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Recorded, isolated staging result for one exact backup restore work selection. */
final readonly class BackupRestoreWorkOutcomeEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $manifestFingerprint,
        public string $reconciliationEvidenceReference,
        public DateTimeImmutable $sourceCutoff,
        public string $destinationContext,
        public int $expectedTargetVersion,
        public string $stagingEvidenceReference,
        public DateTimeImmutable $occurredAt,
        public ?bool $integrityVerified,
        public ?bool $externalEffectsInhibited,
        public ?bool $replaySuppressionApplied,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $manifestFingerprint) !== 1
            || $expectedTargetVersion < 0
            || ! self::isSafeReference($reconciliationEvidenceReference)
            || ! self::isSafeReference($destinationContext)
            || ! self::isSafeReference($stagingEvidenceReference)) {
            throw new InvalidArgumentException('Backup restore work outcome evidence is unavailable.');
        }
    }

    private static function isSafeReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
