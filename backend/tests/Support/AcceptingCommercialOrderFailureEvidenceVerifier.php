<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialOrderFailureBinding;
use App\Application\Commercial\CommercialOrderFailureEvidence;
use App\Application\Commercial\CommercialOrderFailureEvidenceVerifier;

/** Synthetic failure-evidence verifier for isolated tests; never register in application services. */
final readonly class AcceptingCommercialOrderFailureEvidenceVerifier implements CommercialOrderFailureEvidenceVerifier
{
    public function verify(CommercialOrderFailureBinding $binding, CommercialOrderFailureEvidence $evidence): void {}
}
