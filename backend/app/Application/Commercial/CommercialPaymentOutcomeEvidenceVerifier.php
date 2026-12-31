<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/**
 * Authenticates authoritative provider, bank or approved manual evidence for
 * the exact persisted attempt. Implementations must reject forged or replayed
 * evidence and verify the merchant/account, invoice reference, amount,
 * currency and commercial context before returning.
 */
interface CommercialPaymentOutcomeEvidenceVerifier
{
    public function verify(
        CommercialPaymentOutcomeBinding $binding,
        CommercialPaymentOutcomeEvidence $evidence,
    ): void;
}
