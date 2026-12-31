<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Authenticates authoritative provider, bank or approved manual execution evidence. */
interface CommercialExecutionOutcomeEvidenceVerifier
{
    public function verify(
        CommercialExecutionOutcomeBinding $binding,
        string $outcome,
        string $providerReference,
        int $amountMinor,
        string $currency,
        string $evidenceReference,
    ): void;
}
