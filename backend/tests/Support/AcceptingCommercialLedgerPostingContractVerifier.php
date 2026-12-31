<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Application\Commercial\CommercialLedgerCorrectionDefinition;
use App\Application\Commercial\CommercialLedgerPostingContractVerifier;
use App\Application\Commercial\CommercialLedgerPostingDefinition;

/** Synthetic source/template acceptance for isolated ledger feature tests only. */
final class AcceptingCommercialLedgerPostingContractVerifier implements CommercialLedgerPostingContractVerifier
{
    /** @var list<string> */
    public array $verified = [];

    public function verifyOriginal(CommercialLedgerPostingDefinition $posting): void
    {
        $this->verified[] = 'original:'.$posting->sourceEventReference;
    }

    public function verifyCorrection(CommercialLedgerCorrectionDefinition $correction): void
    {
        $this->verified[] = 'correction:'.$correction->originalJournal->value;
    }
}
