<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Current, operation-specific evidence; it grants no copy-removal authority. */
final readonly class OffboardingWindowCompletionEvidence
{
    public function __construct(
        public bool $packageRemainsVerified,
        public bool $authorizedAvailabilityMaintained,
    ) {}
}
