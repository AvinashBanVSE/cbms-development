<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialLedgerPeriodGovernanceEvidenceVerifier;
use App\Application\Commercial\CommercialLedgerPostingContractVerifier;
use App\Application\Commercial\DatabaseCommercialLedgerPeriodGovernanceEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialLedgerPostingContractVerifier;
use Tests\TestCase;

final class CommercialLedgerPostingCompositionTest extends TestCase
{
    public function test_application_composition_keeps_unconfigured_posting_contract_fail_closed(): void
    {
        self::assertInstanceOf(
            FailClosedCommercialLedgerPostingContractVerifier::class,
            app(CommercialLedgerPostingContractVerifier::class),
        );
    }

    public function test_application_composition_uses_exact_database_period_approval_evidence_verifier(): void
    {
        self::assertInstanceOf(
            DatabaseCommercialLedgerPeriodGovernanceEvidenceVerifier::class,
            app(CommercialLedgerPeriodGovernanceEvidenceVerifier::class),
        );
    }
}
