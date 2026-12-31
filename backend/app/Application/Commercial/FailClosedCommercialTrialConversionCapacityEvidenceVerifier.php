<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

final readonly class FailClosedCommercialTrialConversionCapacityEvidenceVerifier implements CommercialTrialConversionCapacityEvidenceVerifier
{
    public function verify(CommercialTrialConversionCapacityBinding $binding): void
    {
        throw new InvalidArgumentException('Commercial Trial conversion capacity verification is unavailable.');
    }
}
