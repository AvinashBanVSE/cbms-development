<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialInitialOfferAcceptanceBinding;
use App\Application\Commercial\CommercialInitialOfferAcceptanceEvidenceVerifier;
use App\Application\Commercial\CommercialSubscriptionActivationBinding;

/** Synthetic onboarding evidence verifier for isolated tests only. */
final class AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier implements CommercialInitialOfferAcceptanceEvidenceVerifier
{
    /** @var list<array<string,mixed>> */
    public array $bindings = [];

    public function verifyAcceptance(CommercialInitialOfferAcceptanceBinding $binding): void
    {
        $this->bindings[] = $binding->toArray();
    }

    /** @var list<array<string,mixed>> */
    public array $activationBindings = [];

    public function verify(CommercialSubscriptionActivationBinding $binding): void
    {
        $this->activationBindings[] = $binding->toArray();
    }
}
