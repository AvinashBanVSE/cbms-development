<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Initial commercial provisioning remains non-serving until evidence verification is registered. */
final readonly class FailClosedCommercialInitialOfferAcceptanceEvidenceVerifier implements CommercialInitialOfferAcceptanceEvidenceVerifier
{
    public function verifyAcceptance(CommercialInitialOfferAcceptanceBinding $binding): void
    {
        throw new InvalidArgumentException('Initial commercial acceptance evidence verification is unavailable.');
    }

    public function verify(CommercialSubscriptionActivationBinding $binding): void
    {
        throw new InvalidArgumentException('Initial commercial activation evidence verification is unavailable.');
    }
}
