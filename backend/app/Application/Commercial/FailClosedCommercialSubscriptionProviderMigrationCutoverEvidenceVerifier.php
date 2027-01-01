<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Keeps provider cutover unavailable until the owning migration contracts are durably verified. */
final readonly class FailClosedCommercialSubscriptionProviderMigrationCutoverEvidenceVerifier implements
    CommercialSubscriptionProviderMigrationCutoverEvidenceVerifier
{
    public function verify(CommercialSubscriptionProviderMigrationCutoverBinding $binding): void
    {
        throw new InvalidArgumentException('Commercial provider migration cutover verification is unavailable.');
    }
}
