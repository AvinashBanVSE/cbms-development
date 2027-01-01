<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Package-bound access window; expiry never authorizes source disposal. Group 13 13.06.R12, R18, R23. */
final readonly class CustomerExportAvailabilityWindow
{
    private function __construct(
        public string $packageId,
        public DateTimeImmutable $availableAt,
        public DateTimeImmutable $expiresAt,
        private string $manifestFingerprint,
        public ?CanonicalIdentifier $offboardingConfigurationId,
    ) {}

    public static function routine(
        CustomerExportManifest $manifest,
        DateTimeImmutable $actuallyAvailableAt,
    ): self {
        if (! $manifest->isVerified()
            || ! $manifest->isCompleteForAuthorizedScope()
            || $manifest->verification === null
            || $actuallyAvailableAt < $manifest->verification->verifiedAt) {
            throw new InvalidArgumentException('Customer export availability is not eligible.');
        }

        return new self(
            $manifest->packageId->value,
            $actuallyAvailableAt,
            $actuallyAvailableAt->modify('+7 days'),
            $manifest->fingerprint(),
            null,
        );
    }

    public static function offboarding(
        CustomerExportManifest $manifest,
        OffboardingDownloadWindow $window,
    ): self {
        if (! $manifest->isVerified()
            || ! $manifest->isCompleteForAuthorizedScope()
            || $manifest->verification === null
            || $window->packageId->value !== $manifest->packageId->value
            || $window->packageReadyAt < $manifest->verification->verifiedAt) {
            throw new InvalidArgumentException('Customer export availability is not eligible.');
        }

        return new self(
            $manifest->packageId->value,
            $window->availableAt,
            $window->closesAt,
            $manifest->fingerprint(),
            $window->configurationId,
        );
    }

    public function allows(CustomerExportManifest $manifest, DateTimeImmutable $at): bool
    {
        return $manifest->packageId->value === $this->packageId
            && $manifest->isVerified()
            && hash_equals($this->manifestFingerprint, $manifest->fingerprint())
            && $at >= $this->availableAt
            && $at < $this->expiresAt;
    }
}
