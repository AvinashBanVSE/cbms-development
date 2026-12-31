<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Checks every current independent restriction and cause before a suspended term is restored. */
interface CommercialSubscriptionRestorationEligibilityEvidenceVerifier
{
    public function verify(CommercialSubscriptionRestorationBinding $binding): void;
}
