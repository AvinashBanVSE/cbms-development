<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialPaymentOutcomeBinding;
use App\Application\Commercial\CommercialPaymentOutcomeEvidence;
use App\Application\Commercial\CommercialPaymentOutcomeEvidenceVerifier;

/** Synthetic evidence verifier for isolated tests; never register in application services. */
final readonly class AcceptingCommercialPaymentOutcomeEvidenceVerifier implements CommercialPaymentOutcomeEvidenceVerifier
{
    public function verify(
        CommercialPaymentOutcomeBinding $binding,
        CommercialPaymentOutcomeEvidence $evidence,
    ): void {}
}
