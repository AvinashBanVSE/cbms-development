<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Verifies already-persisted acceptance and activation evidence inside creation's transaction. */
interface CommercialInitialOfferAcceptanceEvidenceVerifier
{
    public function verify(CommercialInitialOfferAcceptanceBinding $binding): void;
}
