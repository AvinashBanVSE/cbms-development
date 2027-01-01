<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ArchiveManifest;
use App\Shared\Identity\CanonicalIdentifier;

/** Source extraction evidence independent from object upload and retrieval. */
final readonly class ArchiveManifestVerificationEvidence
{
    public function __construct(
        public CanonicalIdentifier $verificationId,
        public CanonicalIdentifier $archiveId,
        public string $sourceManifestFingerprint,
        public ?bool $sourceInventoryComplete,
        public ?bool $encryptionAndKeyRecoverable,
        public ?bool $schemaCompatible,
        public ?bool $dependenciesResolved,
        public ?string $mandatoryAuditEvidenceReference,
    ) {}

    public function passesFor(ArchiveManifest $manifest, CanonicalIdentifier $verificationId): bool
    {
        return $this->verificationId->value === $verificationId->value
            && $this->archiveId->value === $manifest->archiveId->value
            && hash_equals($this->sourceManifestFingerprint, $manifest->fingerprint())
            && $this->sourceInventoryComplete === true
            && $this->encryptionAndKeyRecoverable === true
            && $this->schemaCompatible === true
            && $this->dependenciesResolved === true
            && $this->mandatoryAuditEvidenceReference !== null
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->mandatoryAuditEvidenceReference) === 1;
    }
}
