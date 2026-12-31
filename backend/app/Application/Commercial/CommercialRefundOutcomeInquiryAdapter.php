<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Performs read-only provider status inquiry for an exact persisted refund. */
interface CommercialRefundOutcomeInquiryAdapter
{
    public function methodReference(): string;

    /** Null or transport uncertainty leaves the Processing refund unresolved. */
    public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialRefundExecutionOutcomeEvidence;
}
