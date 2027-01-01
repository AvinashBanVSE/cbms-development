<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Commercial\CommercialLedgerPeriodGovernanceEvidenceVerifier;
use App\Application\Commercial\CommercialLedgerPostingContractVerifier;
use App\Application\Commercial\CommercialPaymentAllocationLedgerPostingService;
use App\Application\Commercial\CommercialPaymentReversalLedgerPostingService;
use App\Application\Commercial\DatabaseCommercialLedgerPeriodGovernanceEvidenceVerifier;
use App\Application\Commercial\DatabaseCommercialLedgerPostingContractVerifier;
use Tests\TestCase;

final class CommercialLedgerPostingCompositionTest extends TestCase
{
    public function test_application_composition_uses_database_evidence_bound_posting_contract_verifier(): void
    {
        self::assertInstanceOf(
            DatabaseCommercialLedgerPostingContractVerifier::class,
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

    public function test_application_composition_registers_internal_allocation_ledger_posting_service(): void
    {
        self::assertInstanceOf(CommercialPaymentAllocationLedgerPostingService::class,
            app(CommercialPaymentAllocationLedgerPostingService::class));
    }

    public function test_application_composition_registers_internal_payment_reversal_ledger_posting_service(): void
    {
        self::assertInstanceOf(CommercialPaymentReversalLedgerPostingService::class,
            app(CommercialPaymentReversalLedgerPostingService::class));
    }
}
