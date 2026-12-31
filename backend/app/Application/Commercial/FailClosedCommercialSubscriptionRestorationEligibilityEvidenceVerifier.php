<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Restoration stays restricted until current cause and restriction checks are registered. */
final readonly class FailClosedCommercialSubscriptionRestorationEligibilityEvidenceVerifier implements CommercialSubscriptionRestorationEligibilityEvidenceVerifier
{
    public function verify(CommercialSubscriptionRestorationBinding $binding): void
    {
        throw new InvalidArgumentException('Commercial subscription restoration eligibility verification is unavailable.');
    }
}
