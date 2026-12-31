<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialExecutionOutcomeBinding;
use App\Application\Commercial\CommercialExecutionOutcomeEvidenceVerifier;

/** Synthetic execution evidence verifier for isolated tests; never register in application services. */
final readonly class AcceptingCommercialExecutionOutcomeEvidenceVerifier implements CommercialExecutionOutcomeEvidenceVerifier
{
    public function verify(
        CommercialExecutionOutcomeBinding $binding,
        string $outcome,
        string $providerReference,
        int $amountMinor,
        string $currency,
        string $evidenceReference,
    ): void {}
}
