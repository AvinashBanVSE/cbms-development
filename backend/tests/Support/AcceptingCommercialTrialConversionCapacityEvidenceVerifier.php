<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialTrialConversionCapacityBinding;
use App\Application\Commercial\CommercialTrialConversionCapacityEvidenceVerifier;

/** Synthetic acceptance used only by isolated commercial lifecycle tests. */
final class AcceptingCommercialTrialConversionCapacityEvidenceVerifier implements CommercialTrialConversionCapacityEvidenceVerifier
{
    /** @var list<CommercialTrialConversionCapacityBinding> */
    public array $bindings = [];

    public function verify(CommercialTrialConversionCapacityBinding $binding): void
    {
        $this->bindings[] = $binding;
    }
}
