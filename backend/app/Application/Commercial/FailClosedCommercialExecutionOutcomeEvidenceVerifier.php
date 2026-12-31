<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Keeps refund, payout and chargeback outcomes non-serving until an authoritative verifier is bound. */
final readonly class FailClosedCommercialExecutionOutcomeEvidenceVerifier implements CommercialExecutionOutcomeEvidenceVerifier
{
    public function verify(
        CommercialExecutionOutcomeBinding $binding,
        string $outcome,
        string $providerReference,
        int $amountMinor,
        string $currency,
        string $evidenceReference,
    ): void {
        throw new InvalidArgumentException('Commercial execution evidence verification is unavailable.');
    }
}
