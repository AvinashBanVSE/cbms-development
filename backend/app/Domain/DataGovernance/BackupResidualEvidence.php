<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Suppression and lawful follow-up facts for one immutable backup manifest. */
final readonly class BackupResidualEvidence
{
    public function __construct(
        public CanonicalIdentifier $operationId,
        public CanonicalIdentifier $backupId,
        public string $backupManifestFingerprint,
        public string $suppressionMarkerEvidenceReference,
        public string $lawfulDeadlineEvidenceReference,
        public string $authorizedSanitizationPathEvidenceReference,
        public string $residualAuditEvidenceReference,
        public ?bool $surgicalAlterationUnsafe,
        public ?bool $normalAccessSuppressed,
        public ?bool $reusePrevented,
        public ?bool $suppressionMarkerDurable,
        public ?bool $lawfulDeadlineEstablished,
        public ?bool $authorizedSanitizationPathEstablished,
        public ?bool $destructionVerified,
    ) {}

    public function passesFor(
        CanonicalIdentifier $operationId,
        BackupRecoveryManifest $backup,
    ): bool {
        return $this->operationId->value === $operationId->value
            && $this->backupId->value === $backup->backupId->value
            && hash_equals($this->backupManifestFingerprint, $backup->fingerprint())
            && self::isSafeRequiredReference($this->suppressionMarkerEvidenceReference)
            && self::isSafeRequiredReference($this->lawfulDeadlineEvidenceReference)
            && self::isSafeRequiredReference($this->authorizedSanitizationPathEvidenceReference)
            && self::isSafeRequiredReference($this->residualAuditEvidenceReference)
            && $this->surgicalAlterationUnsafe === true
            && $this->normalAccessSuppressed === true
            && $this->reusePrevented === true
            && $this->suppressionMarkerDurable === true
            && $this->lawfulDeadlineEstablished === true
            && $this->authorizedSanitizationPathEstablished === true
            && $this->destructionVerified === false;
    }

    private static function isSafeRequiredReference(string $reference): bool
    {
        return preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) === 1;
    }
}
