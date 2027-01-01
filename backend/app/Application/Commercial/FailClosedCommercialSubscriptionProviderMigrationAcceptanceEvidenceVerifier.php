<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Migration remains unavailable until an authoritative target-term acceptance adapter is registered. */
final readonly class FailClosedCommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier implements
    CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier
{
    public function verify(CommercialSubscriptionProviderMigrationAcceptanceBinding $binding): void
    {
        throw new InvalidArgumentException('Commercial provider migration acceptance verification is unavailable.');
    }
}
