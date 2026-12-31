<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialLedgerPeriodGovernanceBinding;
use App\Application\Commercial\CommercialLedgerPeriodGovernanceEvidenceVerifier;

/** Synthetic period-validation and reopening-approval references used only by isolated ledger tests. */
final class AcceptingCommercialLedgerPeriodGovernanceEvidenceVerifier implements CommercialLedgerPeriodGovernanceEvidenceVerifier
{
    /** @var list<CommercialLedgerPeriodGovernanceBinding> */
    public array $bindings = [];

    public function verify(CommercialLedgerPeriodGovernanceBinding $binding): string
    {
        $this->bindings[] = $binding;

        return 'evidence:'.$binding->evidenceKind().':'.$binding->periodReference;
    }
}
