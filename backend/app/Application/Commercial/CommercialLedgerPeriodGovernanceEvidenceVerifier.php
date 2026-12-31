<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Supplies current financial validation for closure and configured approval for reopening. */
interface CommercialLedgerPeriodGovernanceEvidenceVerifier
{
    public function verify(CommercialLedgerPeriodGovernanceBinding $binding): string;
}
