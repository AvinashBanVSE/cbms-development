<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Performs read-only provider status inquiry for an exact persisted payment attempt. */
interface CommercialPaymentOutcomeInquiryAdapter
{
    public function methodReference(): string;

    /** Null or transport uncertainty leaves the Processing attempt unresolved. */
    public function inquire(CommercialPaymentOutcomeBinding $binding): ?CommercialPaymentOutcomeEvidence;
}
