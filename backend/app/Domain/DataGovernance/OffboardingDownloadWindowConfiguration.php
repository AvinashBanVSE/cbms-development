<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/**
 * An explicitly approved offboarding availability duration.
 * Group 13: 13.06.R15.
 */
final readonly class OffboardingDownloadWindowConfiguration
{
    public function __construct(
        public int $durationCalendarDays,
        public CanonicalIdentifier $configurationId,
        public CanonicalIdentifier $contractAuthorizationReference,
        public CanonicalIdentifier $legalApplicabilityReference,
        public bool $approvedUnderContractAndApplicableLaw,
    ) {
        if ($durationCalendarDays < 1 || ! $approvedUnderContractAndApplicableLaw) {
            throw new InvalidArgumentException('Offboarding window configuration is not approved or has an invalid duration.');
        }
    }
}
