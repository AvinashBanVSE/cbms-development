<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Performs read-only provider status inquiry for an exact persisted chargeback. */
interface CommercialChargebackOutcomeInquiryAdapter
{
    public function methodReference(): string;

    /** Null or transport uncertainty leaves the Processing chargeback unresolved. */
    public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialChargebackExecutionOutcomeEvidence;
}
