<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Qualification record bound to one exact backup manifest fingerprint. */
final readonly class BackupRecoveryManifestVerification
{
    public function __construct(
        public CanonicalIdentifier $verificationId,
        public string $manifestFingerprint,
        public DateTimeImmutable $verifiedAt,
        public bool $passed,
    ) {}

    public function passedFor(string $fingerprint): bool
    {
        return $this->passed && hash_equals($this->manifestFingerprint, $fingerprint);
    }
}
