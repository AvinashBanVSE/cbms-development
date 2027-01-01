<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Independent verification evidence bound to the exact immutable manifest fingerprint. */
final readonly class ArchiveManifestVerification
{
    public function __construct(
        public CanonicalIdentifier $verificationId,
        public string $manifestFingerprint,
        public DateTimeImmutable $verifiedAt,
        public bool $inventoryComplete,
        public bool $objectsMatchManifest,
        public bool $decryptable,
        public bool $schemaCompatible,
        public bool $dependenciesResolved,
        public bool $retrievalChecked,
        public string $mandatoryAuditEvidenceReference,
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $manifestFingerprint) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $mandatoryAuditEvidenceReference) !== 1) {
            throw new InvalidArgumentException('Archive verification evidence unavailable.');
        }
    }

    public function passedFor(string $fingerprint): bool
    {
        return hash_equals($fingerprint, $this->manifestFingerprint)
            && $this->inventoryComplete
            && $this->objectsMatchManifest
            && $this->decryptable
            && $this->schemaCompatible
            && $this->dependenciesResolved
            && $this->retrievalChecked
            && preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $this->mandatoryAuditEvidenceReference) === 1;
    }
}
