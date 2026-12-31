<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Ordinary subscription activation stays unavailable until an authoritative evidence adapter is registered. */
final readonly class FailClosedCommercialSubscriptionActivationEvidenceVerifier implements CommercialSubscriptionActivationEvidenceVerifier
{
    public function verify(CommercialSubscriptionActivationBinding $binding): void
    {
        throw new InvalidArgumentException('Commercial subscription activation evidence verification is unavailable.');
    }
}
