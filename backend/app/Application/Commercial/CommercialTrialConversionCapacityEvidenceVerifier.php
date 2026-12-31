<?php

declare(strict_types=1);

namespace App\Application\Commercial;

interface CommercialTrialConversionCapacityEvidenceVerifier
{
    /** Verify measured usage, capacity/overallocation policy and required reservation evidence for this exact conversion. */
    public function verify(CommercialTrialConversionCapacityBinding $binding): void;
}
