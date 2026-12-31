<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Executes one exact, persisted payout through an explicitly selected provider. */
interface CommercialPayoutProviderAdapter
{
    public function methodReference(): string;

    /** A null result means the provider outcome is unknown and needs reconciliation. */
    public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialPayoutOutcomeEvidence;
}
