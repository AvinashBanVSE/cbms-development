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
    ) {
        if (preg_match('/^[a-f0-9]{64}$/D', $manifestFingerprint) !== 1) {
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
            && $this->retrievalChecked;
    }
}
