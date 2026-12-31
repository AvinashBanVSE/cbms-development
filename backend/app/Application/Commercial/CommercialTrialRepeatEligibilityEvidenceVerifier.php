<?php

declare(strict_types=1);

namespace App\Application\Commercial;

interface CommercialTrialRepeatEligibilityEvidenceVerifier
{
    public function verify(CommercialTrialRepeatEligibilityBinding $binding): void;
}
