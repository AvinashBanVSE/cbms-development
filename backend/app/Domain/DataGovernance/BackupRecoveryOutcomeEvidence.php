<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Records actual recovery and separate release evidence without performing a release. */
final readonly class BackupRecoveryOutcomeEvidence
{
    private function __construct(
        public CanonicalIdentifier $outcomeId,
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $manifestFingerprint,
        public DateTimeImmutable $actualRecoveryCutoff,
        public ?int $lostRecordCount,
        public ?int $recoveredRecordCount,
        public ?string $recordCountEvidenceReference,
        public string $verificationEvidenceReference,
        public string $replaySuppressionEvidenceReference,
        public string $reconciliationEvidenceReference,
        public ?bool $productionReleaseApproved,
        public ?string $productionReleaseEvidenceReference,
    ) {
        if ($outcomeId->value === $operationId->value
            || preg_match('/^[a-f0-9]{64}$/D', $manifestFingerprint) !== 1
            || ($lostRecordCount !== null && $lostRecordCount < 0)
            || ($recoveredRecordCount !== null && $recoveredRecordCount < 0)
            || (($lostRecordCount !== null || $recoveredRecordCount !== null)
                && ! self::isSafeRequiredReference($recordCountEvidenceReference))
            || ! self::isSafeRequiredReference($verificationEvidenceReference)
            || ! self::isSafeRequiredReference($replaySuppressionEvidenceReference)
            || ! self::isSafeRequiredReference($reconciliationEvidenceReference)
            || ($productionReleaseApproved === true
                && ! self::isSafeRequiredReference($productionReleaseEvidenceReference))) {
            throw new InvalidArgumentException('Backup recovery outcome evidence is unavailable.');
        }
    }

    public static function record(
        CanonicalIdentifier $outcomeId,
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $source,
        DateTimeImmutable $actualRecoveryCutoff,
        ?int $lostRecordCount,
        ?int $recoveredRecordCount,
        ?string $recordCountEvidenceReference,
        string $verificationEvidenceReference,
        string $replaySuppressionEvidenceReference,
        string $reconciliationEvidenceReference,
        ?bool $productionReleaseApproved,
        ?string $productionReleaseEvidenceReference,
    ): self {
        if (! $source->isQualified()) {
            throw new InvalidArgumentException('Backup recovery outcome source is not qualified.');
        }

        return new self(
            $outcomeId,
            $operationId,
            $source->backupId,
            $source->fingerprint(),
            $actualRecoveryCutoff,
            $lostRecordCount,
            $recoveredRecordCount,
            $recordCountEvidenceReference,
            $verificationEvidenceReference,
            $replaySuppressionEvidenceReference,
            $reconciliationEvidenceReference,
            $productionReleaseApproved,
            $productionReleaseEvidenceReference,
        );
    }

    public function hasApprovedProductionReleaseEvidence(): bool
    {
        return $this->productionReleaseApproved === true
            && self::isSafeRequiredReference($this->productionReleaseEvidenceReference);
    }

    private static function isSafeRequiredReference(?string $reference): bool
    {
        return $reference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
