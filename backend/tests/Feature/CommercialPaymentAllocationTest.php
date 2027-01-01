<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialEventContracts;
use App\Application\Commercial\CommercialInvoiceDefinition;
use App\Application\Commercial\CommercialInvoiceResponsibilityContext;
use App\Application\Commercial\CommercialInvoiceStore;
use App\Application\Commercial\CommercialPaymentAllocationStore;
use App\Application\Commercial\CommercialPaymentAttemptDefinition;
use App\Application\Commercial\CommercialPaymentAttemptState;
use App\Application\Commercial\CommercialPaymentAttemptStore;
use App\Application\Commercial\CommercialPaymentOutcomeEvidence;
use App\Application\Commercial\CommercialPaymentReconciliationDefinition;
use App\Application\Commercial\CommercialPaymentReconciliationStore;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialPaymentOutcomeEvidenceVerifier;
use Tests\Support\CommercialPaymentLedgerPostingTestSupport;
use Tests\TestCase;

final class CommercialPaymentAllocationTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private ?string $deniedOperation = null;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial payment allocation denied.');
        }
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_allocates_successful_payments_atomically_and_closes_the_invoice_only_at_full_total(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $allocation = new CommercialPaymentAllocationStore($this);
        $first = $this->successfulPayment($payments, $actor, $invoice, 1000, 'payment:allocation-1');
        $firstAllocation = $allocation->allocate($first, $invoice, 1000, $actor, 'allocate first payment');
        self::assertSame('partially_paid', DB::table('commercial_invoices')->where('id', $invoice->value)->value('state'));
        self::assertDatabaseHas('commercial_ledger_journals', [
            'context_reference' => 'commercial-account:allocation-1',
            'source_event_reference' => $firstAllocation->value,
            'journal_kind' => 'original', 'state' => 'posted',
        ]);

        $second = $this->successfulPayment($payments, $actor, $invoice, 500, 'payment:allocation-2');
        $finalAllocation = $allocation->allocate($second, $invoice, 500, $actor, 'allocate final payment');
        self::assertSame('paid', DB::table('commercial_invoices')->where('id', $invoice->value)->value('state'));
        $this->deniedOperation = 'commercial_payment_allocations.create';
        try {
            $allocation->allocate($second, $invoice, 500, $actor, 'deny settled allocation replay');
            self::fail('An unauthorized allocation replay returned the existing allocation.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment allocation denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame($finalAllocation->value,
            $allocation->allocate($second, $invoice, 500, $actor, 'allocate final payment')->value);
        self::assertSame(2, DB::table('commercial_payment_allocations')->where('invoice_id', $invoice->value)->count());
        self::assertSame(2, DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_ALLOCATED)->count());
        self::assertSame(2, DB::table('commercial_ledger_journals')
            ->where('context_reference', 'commercial-account:allocation-1')
            ->where('journal_kind', 'original')->where('state', 'posted')->count());
    }

    public function test_allocation_rolls_back_when_the_governed_ledger_template_is_missing(): void
    {
        [$actor, $invoice] = $this->fixtures(configureLedger: false);
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $this->successfulPayment($payments, $actor, $invoice, 1500, 'payment:allocation-no-ledger-template');

        try {
            (new CommercialPaymentAllocationStore($this))->allocate(
                $attempt, $invoice, 1500, $actor, 'reject allocation without governed ledger template',
            );
            self::fail('Payment allocation committed without its governed ledger posting contract.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment allocation ledger posting is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_payment_allocations')->where('payment_attempt_id', $attempt->value)->count());
        self::assertSame('open', DB::table('commercial_invoices')->where('id', $invoice->value)->value('state'));
        self::assertSame(0, DB::table('durable_outbox')->where('event', CommercialEventContracts::PAYMENT_ALLOCATED)->count());
        self::assertSame(0, DB::table('commercial_ledger_journals')->count());
    }

    public function test_rejects_duplicate_and_overallocation(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $allocation = new CommercialPaymentAllocationStore($this);
        $first = $this->successfulPayment($payments, $actor, $invoice, 1000, 'payment:allocation-first');
        $allocation->allocate($first, $invoice, 1000, $actor, 'allocate first payment');
        $attempt = $this->successfulPayment($payments, $actor, $invoice, 600, 'payment:allocation-over');
        try {
            $allocation->allocate($attempt, $invoice, 600, $actor, 'reject over-allocation');
            self::fail('An over-allocation was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial invoice allocation exceeds its payable total.', $exception->getMessage());
        }
        $allocation->allocate($attempt, $invoice, 500, $actor, 'allocate exact invoice total');
        $this->expectExceptionMessage('Attempt conflict');
        $allocation->allocate($attempt, $invoice, 1, $actor, 'reject duplicate allocation');
    }

    public function test_exact_replay_fails_closed_when_its_durable_event_is_missing(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $attempt = $this->successfulPayment(
            new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier),
            $actor, $invoice, 1500, 'payment:allocation-event-integrity',
        );
        $store = new CommercialPaymentAllocationStore($this);
        $allocation = $store->allocate($attempt, $invoice, 1500, $actor, 'allocate payment with event');
        DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_ALLOCATED)
            ->whereRaw("payload->>'allocation_id' = ?", [$allocation->value])->delete();

        try {
            $store->allocate($attempt, $invoice, 1500, $actor, 'reject replay without event');
            self::fail('An allocation replay succeeded without its durable event.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial payment allocation event is unavailable.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('commercial_payment_allocations')
            ->where('payment_attempt_id', $attempt->value)->where('invoice_id', $invoice->value)->count());
    }

    public function test_one_payment_splits_only_within_account_and_reconciles_without_double_counting(): void
    {
        [$actor, $first] = $this->fixtures();
        $second = $this->additionalInvoice($actor, 'commercial-account:allocation-1', 'order:two');
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:other', 'main-portal:direct',
        ), $actor, 'register separate account');
        $other = $this->additionalInvoice($actor, 'commercial-account:other', 'order:other');
        $payment = $this->successfulPayment(new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier), $actor, $first, 1500, 'payment:split');
        $store = new CommercialPaymentAllocationStore($this);
        $store->allocate($payment, $first, 900, $actor, 'first share');
        foreach ([[$other, 600], [$second, 601]] as [$invoice, $amount]) {
            try {
                $store->allocate($payment, $invoice, $amount, $actor, 'deny invalid split');
                self::fail('Invalid payment split accepted.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('allocation is unavailable', $error->getMessage());
            }
        }
        $store->allocate($payment, $second, 600, $actor, 'remaining share');
        $reports = new CommercialPaymentReconciliationStore($this);
        foreach ([[$first, 900], [$second, 600]] as [$invoice, $share]) {
            $report = $reports->report($reports->reconcileInvoice(new CommercialPaymentReconciliationDefinition(
                'main-portal:direct', $invoice, 'reconcile:'.$share,
            ), $actor, 'reconcile invoice share'));
            self::assertSame('matched', $report['outcome']);
            self::assertSame($share, $report['allocated_total_minor']);
            self::assertSame($share, $report['successful_payment_total_minor']);
            self::assertSame([], $report['observations']);
        }
    }

    public function test_payment_cannot_be_split_across_incompatible_invoice_responsibility_contexts(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $incompatible = $this->additionalInvoice($actor, 'commercial-account:allocation-1', 'order:incompatible',
            new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture', 'billing:fixture',
                'tax:other'));
        $payment = $this->successfulPayment(new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier), $actor, $invoice, 1500,
            'payment:incompatible-invoice');

        try {
            (new CommercialPaymentAllocationStore($this))->allocate($payment, $incompatible, 1500, $actor,
                'reject incompatible invoice allocation');
            self::fail('Payment funds were allocated across incompatible tax contexts.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Commercial payment allocation is unavailable.', $error->getMessage());
        }
        self::assertSame(0, DB::table('commercial_payment_allocations')->where('invoice_id', $incompatible->value)->count());
    }

    public function test_partial_allocation_at_due_cutoff_preserves_past_due_until_full_payment(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $this->travelTo(new DateTimeImmutable('2099-01-01T00:00:00Z'));
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $store = new CommercialPaymentAllocationStore($this);
        foreach ([[500, 'past_due'], [1000, 'paid']] as [$amount, $expected]) {
            $payment = $this->successfulPayment($payments, $actor, $invoice, $amount, 'payment:'.$expected);
            $store->allocate($payment, $invoice, $amount, $actor, 'apply overdue payment');
            self::assertSame($expected, DB::table('commercial_invoices')->where('id', $invoice->value)->value('state'));
        }
    }

    private function additionalInvoice(CanonicalIdentifier $actor, string $account, string $source,
        ?CommercialInvoiceResponsibilityContext $responsibility = null): CanonicalIdentifier
    {
        $store = new CommercialInvoiceStore($this);
        $invoice = $store->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', $account, 'INR', new DateTimeImmutable('2099-01-01T00:00:00Z'), [[
                'line_reference' => 'line:split', 'source_reference' => $source,
                'product_reference' => 'customer.base', 'product_version' => 1,
                'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 1500,
            ]], $responsibility ?? new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture',
                'billing:fixture', 'tax:fixture'),
        ), $actor, 'draft second invoice');
        $store->issue($invoice, 1, $actor, 'issue second invoice');
        CommercialPaymentLedgerPostingTestSupport::configure($this, $actor, $account);

        return $invoice;
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier} */
    private function fixtures(bool $configureLedger = true): array
    {
        $actor = CanonicalIdentifier::generate();
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:allocation-1', 'main-portal:direct',
        ), $actor, 'register allocation account');
        $invoice = (new CommercialInvoiceStore($this))->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', 'commercial-account:allocation-1', 'INR',
            new DateTimeImmutable('2099-01-01T00:00:00+00:00'), [[
                'line_reference' => 'line:one', 'source_reference' => 'order:one',
                'product_reference' => 'customer.base', 'product_version' => 1,
                'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 1500,
            ]], new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture',
                'billing:fixture', 'tax:fixture'),
        ), $actor, 'create allocation invoice');
        (new CommercialInvoiceStore($this))->issue($invoice, 1, $actor, 'issue allocation invoice');
        if ($configureLedger) {
            CommercialPaymentLedgerPostingTestSupport::configure($this, $actor, 'commercial-account:allocation-1');
        }

        return [$actor, $invoice];
    }

    private function successfulPayment(CommercialPaymentAttemptStore $payments, CanonicalIdentifier $actor,
        CanonicalIdentifier $invoice, int $amount, string $key): CanonicalIdentifier
    {
        $attempt = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', $amount, 'INR', $key,
        ), $actor, 'initiate allocation payment');
        $payments->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:'.$key, $amount, 'INR', 'evidence:'.$key,
        ), $actor, 'record allocation payment outcome');

        return $attempt;
    }
}
