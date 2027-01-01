<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Verification is bound to one exact recipient-scoped export manifest. */
final readonly class CustomerExportManifestVerification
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
