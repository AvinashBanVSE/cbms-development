<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Verifies persisted acceptance of exact replacement terms before scheduling conversion. */
interface CommercialTrialConversionAcceptanceEvidenceVerifier
{
    public function verify(CommercialTrialConversionAcceptanceBinding $binding): void;
}
