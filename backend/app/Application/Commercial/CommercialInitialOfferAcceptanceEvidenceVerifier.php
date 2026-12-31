<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Verifies initial offer acceptance and its exact activation within creation's transaction. */
interface CommercialInitialOfferAcceptanceEvidenceVerifier extends CommercialSubscriptionActivationEvidenceVerifier
{
    public function verifyAcceptance(CommercialInitialOfferAcceptanceBinding $binding): void;
}
