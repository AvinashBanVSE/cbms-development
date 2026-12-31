<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialInitialOfferAcceptanceBinding;
use App\Application\Commercial\CommercialInitialOfferAcceptanceEvidenceVerifier;

/** Synthetic onboarding evidence verifier for isolated tests only. */
final class AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier implements CommercialInitialOfferAcceptanceEvidenceVerifier
{
    /** @var list<array<string,int|string|null>> */
    public array $bindings = [];

    public function verify(CommercialInitialOfferAcceptanceBinding $binding): void
    {
        $this->bindings[] = $binding->toArray();
    }
}
