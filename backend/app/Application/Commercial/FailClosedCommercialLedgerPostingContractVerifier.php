<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Posting remains non-serving until its source-event and template adapter is registered. */
final readonly class FailClosedCommercialLedgerPostingContractVerifier implements CommercialLedgerPostingContractVerifier
{
    public function verifyOriginal(CommercialLedgerPostingDefinition $posting): void
    {
        throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
    }

    public function verifyCorrection(CommercialLedgerCorrectionDefinition $correction): void
    {
        throw new InvalidArgumentException('Commercial ledger correction posting contract is unavailable.');
    }
}
