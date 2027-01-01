<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;

/** Current, operation-specific evidence; it grants no copy-removal authority. */
final readonly class OffboardingWindowCompletionEvidence
{
    public function __construct(
        public CanonicalIdentifier $packageId,
        public DateTimeImmutable $packageReadyAt,
        public DateTimeImmutable $availableAt,
        public DateTimeImmutable $closesAt,
        public bool $packageRemainsVerified,
        public bool $authorizedAvailabilityMaintained,
        public ?CanonicalIdentifier $configurationId = null,
    ) {}

    public function appliesTo(OffboardingDownloadWindow $window): bool
    {
        return $this->packageId->value === $window->packageId->value
            && $this->packageReadyAt == $window->packageReadyAt
            && $this->availableAt == $window->availableAt
            && $this->closesAt == $window->closesAt
            && $this->configurationId?->value === $window->configurationId?->value;
    }
}
