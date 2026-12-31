<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Period closure and reopening remain non-serving until their owning evidence adapters are registered. */
final readonly class FailClosedCommercialLedgerPeriodGovernanceEvidenceVerifier implements CommercialLedgerPeriodGovernanceEvidenceVerifier
{
    public function verify(CommercialLedgerPeriodGovernanceBinding $binding): string
    {
        if ($binding->operation === 'close') {
            throw new InvalidArgumentException('Commercial financial period validation is unavailable.');
        }
        throw new InvalidArgumentException('Commercial financial period reopening approval is unavailable.');
    }
}
