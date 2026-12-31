<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Keeps order failure transitions non-serving until an authoritative verifier is bound. */
final readonly class FailClosedCommercialOrderFailureEvidenceVerifier implements CommercialOrderFailureEvidenceVerifier
{
    public function verify(CommercialOrderFailureBinding $binding, CommercialOrderFailureEvidence $evidence): void
    {
        throw new InvalidArgumentException('Commercial order failure evidence verification is unavailable.');
    }
}
