<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialSubscriptionRestorationBinding;
use App\Application\Commercial\CommercialSubscriptionRestorationEligibilityEvidenceVerifier;

/** Synthetic current-restriction acceptance used only by isolated lifecycle tests. */
final class AcceptingCommercialSubscriptionRestorationEligibilityEvidenceVerifier implements CommercialSubscriptionRestorationEligibilityEvidenceVerifier
{
    /** @var list<CommercialSubscriptionRestorationBinding> */
    public array $bindings = [];

    public function verify(CommercialSubscriptionRestorationBinding $binding): void
    {
        $this->bindings[] = $binding;
    }
}
