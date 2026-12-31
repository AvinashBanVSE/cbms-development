<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Executes one exact, persisted chargeback through an explicitly selected provider. */
interface CommercialChargebackProviderAdapter
{
    public function methodReference(): string;

    /** A null result means the provider outcome is unknown and needs reconciliation. */
    public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialChargebackExecutionOutcomeEvidence;
}
