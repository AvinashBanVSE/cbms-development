<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialSubscriptionActivationBinding;
use App\Application\Commercial\CommercialSubscriptionActivationEvidenceVerifier;

/** Synthetic acceptance used only by isolated commercial lifecycle tests. */
final class AcceptingCommercialSubscriptionActivationEvidenceVerifier implements CommercialSubscriptionActivationEvidenceVerifier
{
    /** @var list<CommercialSubscriptionActivationBinding> */
    public array $bindings = [];

    public function verify(CommercialSubscriptionActivationBinding $binding): void
    {
        $this->bindings[] = $binding;
    }
}
