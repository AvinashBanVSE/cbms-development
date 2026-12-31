<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Keeps payment outcomes non-serving until an authoritative verifier is bound. */
final readonly class FailClosedCommercialPaymentOutcomeEvidenceVerifier implements CommercialPaymentOutcomeEvidenceVerifier
{
    public function verify(
        CommercialPaymentOutcomeBinding $binding,
        CommercialPaymentOutcomeEvidence $evidence,
    ): void {
        throw new InvalidArgumentException('Commercial payment evidence verification is unavailable.');
    }
}
