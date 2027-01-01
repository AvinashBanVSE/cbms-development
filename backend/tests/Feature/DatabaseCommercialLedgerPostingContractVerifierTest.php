<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialChargebackExecutionDefinition;
use App\Application\Commercial\CommercialChargebackExecutionOutcomeEvidence;
use App\Application\Commercial\CommercialChargebackExecutionState;
use App\Application\Commercial\CommercialChargebackExecutionStore;
use App\Application\Commercial\CommercialEventContracts;
use App\Application\Commercial\CommercialInvoiceDefinition;
use App\Application\Commercial\CommercialInvoiceResponsibilityContext;
use App\Application\Commercial\CommercialInvoiceStore;
use App\Application\Commercial\CommercialLedgerPostingDefinition;
use App\Application\Commercial\CommercialLedgerPostingTemplateDefinition;
use App\Application\Commercial\CommercialLedgerPostingTemplateStore;
use App\Application\Commercial\CommercialLedgerStore;
use App\Application\Commercial\CommercialPaymentAllocationLedgerPostingService;
use App\Application\Commercial\CommercialPaymentAllocationStore;
use App\Application\Commercial\CommercialPaymentAttemptDefinition;
use App\Application\Commercial\CommercialPaymentAttemptState;
use App\Application\Commercial\CommercialPaymentAttemptStore;
use App\Application\Commercial\CommercialPaymentOutcomeEvidence;
use App\Application\Commercial\CommercialPaymentReversalLedgerPostingService;
use App\Application\Commercial\CommercialRefundExecutionDefinition;
use App\Application\Commercial\CommercialRefundExecutionOutcomeEvidence;
use App\Application\Commercial\CommercialRefundExecutionState;
use App\Application\Commercial\CommercialRefundExecutionStore;
use App\Application\Commercial\DatabaseCommercialLedgerPostingContractVerifier;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialExecutionOutcomeEvidenceVerifier;
use Tests\Support\AcceptingCommercialLedgerPostingContractVerifier;
use Tests\Support\AcceptingCommercialPaymentOutcomeEvidenceVerifier;
use Tests\TestCase;

final class DatabaseCommercialLedgerPostingContractVerifierTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_verifies_exact_durable_allocation_and_configured_two_line_mapping(): void
    {
        [$actor, $allocation] = $this->allocatedPayment();
        $this->registerMapping($actor);
        $definition = $this->posting($allocation->value, 1500);

        (new DatabaseCommercialLedgerPostingContractVerifier)->verifyOriginal($definition);

        $event = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_ALLOCATED)
            ->whereRaw("payload->>'allocation_id' = ?", [$allocation->value])->first();
        self::assertNotNull($event);
        self::assertSame(1, DB::table('commercial_ledger_posting_templates')
            ->where('context_reference', 'commercial-account:ledger-verifier')->count());
    }

    public function test_application_service_posts_and_replays_an_allocation_from_governed_configuration(): void
    {
        [$actor, $allocation] = $this->allocatedPayment();
        $this->registerMapping($actor);
        $this->openLedgerPeriod($actor);
        $ledger = new CommercialLedgerStore($this, new DatabaseCommercialLedgerPostingContractVerifier);
        $service = new CommercialPaymentAllocationLedgerPostingService(
            $ledger, new DatabaseCommercialLedgerPostingContractVerifier,
        );

        $journal = $service->postAllocation($allocation, $actor, 'post governed payment allocation');
        $ledger->closePeriod('commercial-account:ledger-verifier', 'period:ledger-verifier', $actor,
            'close allocation ledger period');
        self::assertSame($journal->value,
            $service->postAllocation($allocation, $actor, 'replay governed payment allocation')->value);
        self::assertSame('posted', DB::table('commercial_ledger_journals')->where('id', $journal->value)->value('state'));
        self::assertSame(2, DB::table('commercial_ledger_entries')->where('journal_id', $journal->value)->count());
        self::assertSame(1, DB::table('commercial_ledger_journals')
            ->where('source_event_reference', $allocation->value)->count());
    }

    public function test_application_service_fails_closed_without_a_governed_mapping(): void
    {
        [$actor, $allocation] = $this->allocatedPayment();
        $this->openLedgerPeriod($actor);
        try {
            (new CommercialPaymentAllocationLedgerPostingService(
                new CommercialLedgerStore($this, new DatabaseCommercialLedgerPostingContractVerifier),
                new DatabaseCommercialLedgerPostingContractVerifier,
            ))->postAllocation($allocation, $actor, 'reject unconfigured allocation posting');
            self::fail('An allocation without governed ledger configuration was posted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment allocation ledger posting is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_ledger_journals')
            ->where('source_event_reference', $allocation->value)->count());
    }

    public function test_rejects_missing_mapping_and_amount_mismatch(): void
    {
        [$actor, $allocation] = $this->allocatedPayment();
        $verifier = new DatabaseCommercialLedgerPostingContractVerifier;
        try {
            $verifier->verifyOriginal($this->posting($allocation->value, 1500));
            self::fail('An allocation without a governed posting template was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger source-event posting contract is unavailable.', $exception->getMessage());
        }

        $this->registerMapping($actor);
        try {
            $verifier->verifyOriginal($this->posting(
                $allocation->value, 1500, 'commercial-account:other-tenant',
            ));
            self::fail('An allocation from another commercial account context was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger source-event posting contract is unavailable.', $exception->getMessage());
        }
        try {
            $verifier->verifyOriginal($this->posting($allocation->value, 1499));
            self::fail('A posting amount that differs from the allocation was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial ledger source-event posting contract is unavailable.', $exception->getMessage());
        }
    }

    public function test_verifies_exact_reversal_only_after_successful_full_refund_evidence(): void
    {
        [$actor, $allocation] = $this->allocatedPayment();
        $this->registerMapping($actor);
        $original = $this->postOriginalJournal($actor, $allocation->value);
        $refund = $this->refund($actor, $allocation->value, 1500, 'refund:ledger-reversal-full');
        $service = new CommercialPaymentReversalLedgerPostingService(
            new CommercialLedgerStore($this, new DatabaseCommercialLedgerPostingContractVerifier),
        );
        $posted = $service->postReversal($original, $refund, $actor, 'post evidenced full refund reversal');
        self::assertSame($posted->value,
            $service->postReversal($original, $refund, $actor, 'replay evidenced full refund reversal')->value);

        self::assertSame($original->value, DB::table('commercial_ledger_journals')->where('id', $posted->value)
            ->value('linked_journal_id'));
        self::assertSame('reversal', DB::table('commercial_ledger_journals')->where('id', $posted->value)
            ->value('journal_kind'));
    }

    public function test_one_full_refund_event_posts_exact_reversals_for_every_split_allocation_journal(): void
    {
        [$actor, $allocations] = $this->splitAllocatedPayment();
        $this->registerMapping($actor);
        $originals = array_map(fn (CanonicalIdentifier $allocation): CanonicalIdentifier => $this->postOriginalJournal($actor, $allocation->value), $allocations);
        $refund = $this->refund($actor, $allocations[0]->value, 1500, 'refund:ledger-split-full');
        $service = new CommercialPaymentReversalLedgerPostingService(
            new CommercialLedgerStore($this, new DatabaseCommercialLedgerPostingContractVerifier),
        );

        $reversals = [];
        foreach ($originals as $original) {
            $reversal = $service->postReversal($original, $refund, $actor,
                'post split allocation refund reversal');
            self::assertSame($original->value, DB::table('commercial_ledger_journals')
                ->where('id', $reversal->value)->value('linked_journal_id'));
            self::assertSame($reversal->value, $service->postReversal($original, $refund, $actor,
                'replay split allocation refund reversal')->value);
            $reversals[] = $reversal->value;
        }

        self::assertCount(2, $reversals);
        self::assertSame(2, DB::table('commercial_ledger_journals')->where('source_event_reference', $refund->value)
            ->where('journal_kind', 'reversal')->count());
    }

    public function test_one_full_chargeback_event_posts_exact_reversals_for_every_split_allocation_journal(): void
    {
        [$actor, $allocations] = $this->splitAllocatedPayment();
        $this->registerMapping($actor);
        $originals = array_map(fn (CanonicalIdentifier $allocation): CanonicalIdentifier => $this->postOriginalJournal($actor, $allocation->value), $allocations);
        $chargeback = $this->chargeback($actor, $allocations[0]->value, 1500, 'chargeback:ledger-split-full');
        $service = new CommercialPaymentReversalLedgerPostingService(
            new CommercialLedgerStore($this, new DatabaseCommercialLedgerPostingContractVerifier),
        );

        $reversals = [];
        foreach ($originals as $original) {
            $reversal = $service->postReversal($original, $chargeback, $actor,
                'post split allocation chargeback reversal');
            self::assertSame($original->value, DB::table('commercial_ledger_journals')
                ->where('id', $reversal->value)->value('linked_journal_id'));
            self::assertSame($reversal->value, $service->postReversal($original, $chargeback, $actor,
                'replay split allocation chargeback reversal')->value);
            $reversals[] = $reversal->value;
        }

        self::assertCount(2, $reversals);
        self::assertSame(2, DB::table('commercial_ledger_journals')->where('source_event_reference', $chargeback->value)
            ->where('journal_kind', 'reversal')->count());
    }

    public function test_rejects_reversal_without_full_payment_reversal_event(): void
    {
        [$actor, $allocation] = $this->allocatedPayment();
        $this->registerMapping($actor);
        $original = $this->postOriginalJournal($actor, $allocation->value);
        $refund = $this->refund($actor, $allocation->value, 500, 'refund:ledger-reversal-partial');

        try {
            (new CommercialPaymentReversalLedgerPostingService(
                new CommercialLedgerStore($this, new DatabaseCommercialLedgerPostingContractVerifier),
            ))->postReversal($original, $refund, $actor, 'reject partial refund ledger reversal');
            self::fail('A partial refund without a full reversal event posted a full journal reversal.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment reversal ledger evidence is unavailable.', $exception->getMessage());
        }
    }

    public function test_rejects_reversal_event_for_a_different_payment_than_the_original_journal(): void
    {
        [$actor, $invoice, $firstAttempt] = $this->successfulPaymentFixture();
        $allocations = new CommercialPaymentAllocationStore($this);
        $originalAllocation = $allocations->allocate($firstAttempt, $invoice, 750, $actor,
            'allocate original journal payment');

        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $secondAttempt = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 750, 'INR', 'payment:ledger-verifier-second',
        ), $actor, 'initiate second payment');
        $payments->recordOutcome($secondAttempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:ledger-verifier-second', 750, 'INR',
            'evidence:ledger-verifier-second',
        ), $actor, 'record second payment outcome');
        $secondAllocation = $allocations->allocate($secondAttempt, $invoice, 750, $actor,
            'allocate second payment');

        $original = $this->postOriginalJournal($actor, $originalAllocation->value);
        $refund = $this->refund($actor, $secondAllocation->value, 750, 'refund:ledger-different-payment');
        $ledger = new CommercialLedgerStore($this, new AcceptingCommercialLedgerPostingContractVerifier);

        try {
            (new CommercialPaymentReversalLedgerPostingService($ledger))->postReversal(
                $original, $refund, $actor, 'reject cross-payment ledger reversal',
            );
            self::fail('A reversal event for another Payment reversed an unrelated original journal.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment reversal ledger evidence is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_ledger_journals')->where('journal_kind', 'reversal')->count());
    }

    public function test_verifies_exact_reversal_after_successful_full_chargeback_evidence(): void
    {
        [$actor, $allocation] = $this->allocatedPayment();
        $this->registerMapping($actor);
        $original = $this->postOriginalJournal($actor, $allocation->value);
        $chargeback = $this->chargeback($actor, $allocation->value, 1500, 'chargeback:ledger-reversal-full');
        $posted = (new CommercialPaymentReversalLedgerPostingService(
            new CommercialLedgerStore($this, new DatabaseCommercialLedgerPostingContractVerifier),
        ))->postReversal($original, $chargeback, $actor, 'post evidenced full chargeback reversal');

        self::assertSame($original->value, DB::table('commercial_ledger_journals')->where('id', $posted->value)
            ->value('linked_journal_id'));
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier} */
    private function allocatedPayment(): array
    {
        [$actor, $invoice, $attempt] = $this->successfulPaymentFixture();
        $allocation = (new CommercialPaymentAllocationStore($this))->allocate(
            $attempt, $invoice, 1500, $actor, 'allocate ledger verifier payment',
        );

        return [$actor, $allocation];
    }

    /** @return array{CanonicalIdentifier,list<CanonicalIdentifier>} */
    private function splitAllocatedPayment(): array
    {
        [$actor, $invoice, $attempt] = $this->successfulPaymentFixture();
        $allocations = new CommercialPaymentAllocationStore($this);
        $first = $allocations->allocate($attempt, $invoice, 500, $actor, 'allocate first ledger verifier split');
        $second = $allocations->allocate($attempt, $invoice, 1000, $actor, 'allocate second ledger verifier split');

        return [$actor, [$first, $second]];
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,CanonicalIdentifier} */
    private function successfulPaymentFixture(): array
    {
        $actor = CanonicalIdentifier::generate();
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:ledger-verifier', 'main-portal:direct',
        ), $actor, 'register ledger verifier account');
        $invoice = (new CommercialInvoiceStore($this))->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', 'commercial-account:ledger-verifier', 'INR',
            new DateTimeImmutable('2099-01-01T00:00:00Z'), [[
                'line_reference' => 'line:ledger-verifier', 'source_reference' => 'order:ledger-verifier',
                'product_reference' => 'customer.base', 'product_version' => 1,
                'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 1500,
            ]], new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture',
                'billing:fixture', 'tax:fixture'),
        ), $actor, 'draft ledger verifier invoice');
        (new CommercialInvoiceStore($this))->issue($invoice, 1, $actor, 'issue ledger verifier invoice');
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:ledger-verifier',
        ), $actor, 'initiate ledger verifier payment');
        $payments->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:ledger-verifier', 1500, 'INR',
            'evidence:ledger-verifier',
        ), $actor, 'record ledger verifier outcome');

        return [$actor, $invoice, $attempt];
    }

    private function registerMapping(CanonicalIdentifier $actor): void
    {
        $ledger = new CommercialLedgerStore($this);
        $ledger->registerAccount('commercial-account:ledger-verifier', 'ledger:cash:verifier', 'INR', $actor,
            'register verifier debit account');
        $ledger->registerAccount('commercial-account:ledger-verifier', 'ledger:receivable:verifier', 'INR', $actor,
            'register verifier credit account');
        (new CommercialLedgerPostingTemplateStore($this))->register(new CommercialLedgerPostingTemplateDefinition(
            'commercial-account:ledger-verifier', 'template:payment-allocation:verifier', 1,
            'payment-allocation.debit', 'ledger:cash:verifier',
            'payment-allocation.credit', 'ledger:receivable:verifier',
            new DateTimeImmutable('2000-01-01T00:00:00Z'),
        ), $actor, 'register verifier posting mapping');
    }

    private function postOriginalJournal(CanonicalIdentifier $actor, string $allocation): CanonicalIdentifier
    {
        $ledger = new CommercialLedgerStore($this, new AcceptingCommercialLedgerPostingContractVerifier);
        $this->openLedgerPeriod($actor, $ledger);
        $posting = $this->posting($allocation, 1500);

        return $ledger->post(new CommercialLedgerPostingDefinition(
            $posting->contextReference, $posting->periodReference, $posting->currencyCode,
            $posting->sourceEventReference, $posting->idempotencyKey, $posting->eventAt, $posting->effectiveAt,
            $posting->entries,
        ), $actor, 'post allocation-backed original journal');
    }

    private function openLedgerPeriod(CanonicalIdentifier $actor, ?CommercialLedgerStore $ledger = null): void
    {
        ($ledger ?? new CommercialLedgerStore($this))->openPeriod(
            'commercial-account:ledger-verifier', 'period:ledger-verifier',
            new DateTimeImmutable('2000-01-01T00:00:00Z'), new DateTimeImmutable('2100-01-01T00:00:00Z'),
            $actor, 'open ledger verifier period',
        );
    }

    private function refund(CanonicalIdentifier $actor, string $allocation, int $amount, string $key): CanonicalIdentifier
    {
        $attemptReference = DB::table('commercial_payment_allocations')->where('id', $allocation)
            ->value('payment_attempt_id');
        self::assertIsString($attemptReference);
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', CanonicalIdentifier::fromString($attemptReference), $amount, 'INR', $key,
        ), $actor, 'initiate ledger verifier refund');
        $refunds->process($refund, 1, $actor, 'process ledger verifier refund');
        $refunds->recordOutcome($refund, 2, new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:'.$key, $amount, 'INR', 'evidence:'.$key,
        ), $actor, 'record ledger verifier refund');

        return $refund;
    }

    private function chargeback(
        CanonicalIdentifier $actor,
        string $allocation,
        int $amount,
        string $key,
    ): CanonicalIdentifier {
        $attemptReference = DB::table('commercial_payment_allocations')->where('id', $allocation)
            ->value('payment_attempt_id');
        self::assertIsString($attemptReference);
        $chargebacks = new CommercialChargebackExecutionStore(
            $this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier,
        );
        $chargeback = $chargebacks->initiate(new CommercialChargebackExecutionDefinition(
            'main-portal:direct', CanonicalIdentifier::fromString($attemptReference), $amount, 'INR', $key,
        ), $actor, 'initiate ledger verifier chargeback');
        $chargebacks->process($chargeback, 1, $actor, 'process ledger verifier chargeback');
        $chargebacks->recordOutcome($chargeback, 2, new CommercialChargebackExecutionOutcomeEvidence(
            CommercialChargebackExecutionState::Successful, 'provider:'.$key, $amount, 'INR', 'evidence:'.$key,
        ), $actor, 'record ledger verifier chargeback');

        return $chargeback;
    }

    private function posting(
        string $allocation,
        int $amount,
        string $context = 'commercial-account:ledger-verifier',
    ): CommercialLedgerPostingDefinition {
        $event = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_ALLOCATED)
            ->whereRaw("payload->>'allocation_id' = ?", [$allocation])->first(['created_at']);
        self::assertNotNull($event);
        self::assertIsString($event->created_at);
        $eventAt = CarbonImmutable::parse($event->created_at);

        return new CommercialLedgerPostingDefinition(
            $context, 'period:ledger-verifier', 'INR', $allocation, 'posting:ledger-verifier:'.$allocation,
            $eventAt, $eventAt, [
                ['line_reference' => 'payment-allocation.debit', 'account_reference' => 'ledger:cash:verifier',
                    'side' => 'debit', 'amount_minor' => $amount],
                ['line_reference' => 'payment-allocation.credit', 'account_reference' => 'ledger:receivable:verifier',
                    'side' => 'credit', 'amount_minor' => $amount],
            ],
        );
    }
}
