<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Trial conversion stays unavailable until its authoritative acceptance adapter is registered. */
final readonly class FailClosedCommercialTrialConversionAcceptanceEvidenceVerifier implements CommercialTrialConversionAcceptanceEvidenceVerifier
{
    public function verify(CommercialTrialConversionAcceptanceBinding $binding): void
    {
        throw new InvalidArgumentException('Commercial Trial conversion acceptance verification is unavailable.');
    }
}
