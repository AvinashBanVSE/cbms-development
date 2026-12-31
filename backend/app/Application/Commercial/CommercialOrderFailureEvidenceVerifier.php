<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Authenticates decisive evidence that the exact pending order mutation did not complete. */
interface CommercialOrderFailureEvidenceVerifier
{
    public function verify(CommercialOrderFailureBinding $binding, CommercialOrderFailureEvidence $evidence): void;
}
