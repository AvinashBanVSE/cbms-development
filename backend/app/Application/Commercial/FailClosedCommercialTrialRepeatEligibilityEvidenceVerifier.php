<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

final readonly class FailClosedCommercialTrialRepeatEligibilityEvidenceVerifier implements CommercialTrialRepeatEligibilityEvidenceVerifier
{
    public function verify(CommercialTrialRepeatEligibilityBinding $binding): void
    {
        throw new InvalidArgumentException('Commercial Trial repeat eligibility evidence verification is unavailable.');
    }
}
