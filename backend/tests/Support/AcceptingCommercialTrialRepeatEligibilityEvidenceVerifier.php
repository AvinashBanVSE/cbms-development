<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialTrialRepeatEligibilityBinding;
use App\Application\Commercial\CommercialTrialRepeatEligibilityEvidenceVerifier;

final class AcceptingCommercialTrialRepeatEligibilityEvidenceVerifier implements CommercialTrialRepeatEligibilityEvidenceVerifier
{
    /** @var list<CommercialTrialRepeatEligibilityBinding> */
    public array $bindings = [];

    public function verify(CommercialTrialRepeatEligibilityBinding $binding): void
    {
        $this->bindings[] = $binding;
    }
}
