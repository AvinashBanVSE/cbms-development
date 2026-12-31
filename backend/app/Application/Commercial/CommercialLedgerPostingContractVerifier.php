<?php

declare(strict_types=1);

namespace App\Application\Commercial;

/** Verifies source-event evidence and the exact governed posting template. */
interface CommercialLedgerPostingContractVerifier
{
    public function verifyOriginal(CommercialLedgerPostingDefinition $posting): void;

    public function verifyCorrection(CommercialLedgerCorrectionDefinition $correction): void;
}
