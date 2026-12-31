<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Performs read-only bank/provider status inquiry for an exact persisted payout. */
interface CommercialPayoutOutcomeInquiryAdapter
{
    public function methodReference(): string;

    /** Null or transport uncertainty leaves the Processing payout unresolved. */
    public function inquire(CommercialExecutionOutcomeBinding $binding): ?CommercialPayoutOutcomeEvidence;
}
