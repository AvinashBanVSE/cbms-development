<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Executes one exact, persisted refund through an explicitly selected provider. */
interface CommercialRefundProviderAdapter
{
    public function methodReference(): string;

    /** A null result means the provider outcome is unknown and needs reconciliation. */
    public function submit(CommercialExecutionOutcomeBinding $binding): ?CommercialRefundExecutionOutcomeEvidence;
}
