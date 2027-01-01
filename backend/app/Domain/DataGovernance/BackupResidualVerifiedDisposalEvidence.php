<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Actual per-copy reconciliation facts for a claimed verified backup-residual disposal. */
final readonly class BackupResidualVerifiedDisposalEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $backupManifestFingerprint,
        public string $scopeReference,
        public DateTimeImmutable $backupCutoff,
        public string $suppressionMarkerEvidenceReference,
        public string $lawfulDeadlineEvidenceReference,
        public string $authorizedSanitizationPathEvidenceReference,
        public string $residualAuditEvidenceReference,
        public string $copyOutcomeEvidenceReference,
        public string $copyOutcomeFingerprint,
        public DateTimeImmutable $verifiedAt,
        public int $requiredCopyCount,
        public int $verifiedCopyCount,
        public int $unresolvedCopyCount,
        public ?bool $normalAccessSuppressed,
        public ?bool $backupReusePrevented,
        public ?bool $destructionPerformed,
        public ?bool $allRequiredCopiesVerified,
        public ?bool $withinDefinedScope,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $backupManifestFingerprint) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $copyOutcomeFingerprint) !== 1
            || min($requiredCopyCount, $verifiedCopyCount, $unresolvedCopyCount) < 0
            || ! self::isSafeReference($scopeReference)
            || ! self::isSafeReference($suppressionMarkerEvidenceReference)
            || ! self::isSafeReference($lawfulDeadlineEvidenceReference)
            || ! self::isSafeReference($authorizedSanitizationPathEvidenceReference)
            || ! self::isSafeReference($residualAuditEvidenceReference)
            || ! self::isSafeReference($copyOutcomeEvidenceReference)) {
            throw new InvalidArgumentException('Backup residual verified disposal evidence is unavailable.');
        }
    }

    private static function isSafeReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
