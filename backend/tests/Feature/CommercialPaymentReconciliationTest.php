<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialChargebackExecutionDefinition;
use App\Application\Commercial\CommercialChargebackExecutionStore;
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
use App\Application\Commercial\CommercialRefundExecutionDefinition;
use App\Application\Commercial\CommercialRefundExecutionOutcomeEvidence;
use App\Application\Commercial\CommercialRefundExecutionState;
use App\Application\Commercial\CommercialRefundExecutionStore;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialExecutionOutcomeEvidenceVerifier;
use Tests\Support\AcceptingCommercialPaymentOutcomeEvidenceVerifier;
use Tests\Support\CommercialPaymentLedgerPostingTestSupport;
use Tests\TestCase;

final class CommercialPaymentReconciliationTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private ?string $deniedOperation = null;

    public function test_payment_allocation_and_reconciliation_reasons_reject_control_characters_and_malformed_utf8(): void
    {
        $actor = CanonicalIdentifier::generate();
        $attempt = CanonicalIdentifier::generate();
        $invoice = CanonicalIdentifier::generate();
        $reconciliation = new CommercialPaymentReconciliationStore($this);
        $allocation = new CommercialPaymentAllocationStore($this);
        $definition = new CommercialPaymentReconciliationDefinition(
            'main-portal:reason', $invoice, 'reconciliation:reason-validation',
        );
        foreach (["line\nbreak", "line\rbreak", "tab\tbyte", "control\x01byte", "delete\x7fbyte", "malformed\xffutf8"] as $reason) {
            try {
                $allocation->allocate($attempt, $invoice, 1, $actor, $reason);
                self::fail('An invalid payment allocation reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial payment allocation reason is unavailable.', $exception->getMessage());
            }
            try {
                $reconciliation->reconcileInvoice($definition, $actor, $reason);
                self::fail('An invalid payment reconciliation reason was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial reconciliation reason is unavailable.', $exception->getMessage());
            }
        }
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial reconciliation creation denied.');
        }
    }

    public function test_reconciliation_records_a_matched_invoice_payment_allocation_snapshot(): void
    {
        [$actor, $invoice, $payment] = $this->fixtures();
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:reconciliation-matched',
        ), $actor, 'initiate reconciliation payment');
        $payments->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:reconciliation-matched', 1500, 'INR',
            'evidence:reconciliation-matched',
        ), $actor, 'confirm reconciliation payment');
        (new CommercialPaymentAllocationStore($this))->allocate($attempt, $invoice, 1500, $actor,
            'allocate reconciliation payment');

        $reconciliations = new CommercialPaymentReconciliationStore($this);
        $reconciliation = $reconciliations->reconcileInvoice(new CommercialPaymentReconciliationDefinition(
            'main-portal:direct', $invoice, 'reconciliation:matched',
        ), $actor, 'reconcile matched invoice');
        $report = $reconciliations->report($reconciliation);
        self::assertSame('matched', $report['outcome']);
        self::assertSame(1500, $report['successful_payment_total_minor']);
        self::assertSame(1500, $report['allocated_total_minor']);
        $paymentRecords = $report['payment_records'] ?? null;
        self::assertIsArray($paymentRecords);
        self::assertCount(1, $paymentRecords);
        $paymentRecord = $paymentRecords[0] ?? null;
        self::assertIsArray($paymentRecord);
        self::assertIsString($paymentRecord['payment_id'] ?? null);
        self::assertNotSame($attempt->value, $paymentRecord['payment_id']);
        self::assertSame($attempt->value, $paymentRecord['payment_attempt_id']);
        self::assertSame('successful', $paymentRecord['state']);
        self::assertSame([], $report['exceptions']);
    }

    public function test_reconciliation_reads_payment_allocations_and_reversal_states_in_one_database_snapshot(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            if (str_contains($query->sql, 'WITH target_allocations AS MATERIALIZED')) {
                $statements[] = $query->sql;
            }
        });

        (new CommercialPaymentReconciliationStore($this))->reconcileInvoice(
            new CommercialPaymentReconciliationDefinition(
                'main-portal:direct', $invoice, 'reconciliation:single-source-snapshot',
            ),
            $actor,
            'reconcile using one source snapshot',
        );

        self::assertCount(1, $statements);
        self::assertSame(2, substr_count(
            $statements[0],
            'payment_attempt_id IN (SELECT id FROM payment_snapshot)',
        ));
        foreach ([
            'commercial_payment_allocations',
            'commercial_payment_attempts',
            'commercial_payments',
            'commercial_refund_executions',
            'commercial_chargeback_executions',
        ] as $table) {
            self::assertStringContainsString($table, $statements[0]);
        }
    }

    public function test_full_refund_preserves_gross_payment_and_reports_reversed_and_net_amounts(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:reconciliation-full-refund',
        ), $actor, 'initiate full refund reconciliation payment');
        $payments->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:reconciliation-full-refund', 1500, 'INR',
            'evidence:reconciliation-full-refund',
        ), $actor, 'confirm full refund reconciliation payment');
        (new CommercialPaymentAllocationStore($this))->allocate($attempt, $invoice, 1500, $actor,
            'allocate full refund reconciliation payment');
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $attempt, 1500, 'INR', 'refund:reconciliation-full-refund',
        ), $actor, 'initiate full reconciliation refund');
        $refunds->recordOutcome($refund, 1, new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:reconciliation-full-refund-outcome', 1500, 'INR',
            'evidence:reconciliation-full-refund-outcome',
        ), $actor, 'confirm full reconciliation refund');

        $reconciliations = new CommercialPaymentReconciliationStore($this);
        $reconciliation = $reconciliations->reconcileInvoice(new CommercialPaymentReconciliationDefinition(
            'main-portal:direct', $invoice, 'reconciliation:full-refund',
        ), $actor, 'reconcile fully refunded Payment');
        $report = $reconciliations->report($reconciliation);
        self::assertSame('matched', $report['outcome']);
        self::assertSame(1500, $report['successful_payment_total_minor']);
        self::assertSame([], $report['exceptions']);
        $paymentRecords = $report['payment_records'] ?? null;
        self::assertIsArray($paymentRecords);
        self::assertCount(1, $paymentRecords);
        $paymentRecord = $paymentRecords[0] ?? null;
        self::assertIsArray($paymentRecord);
        self::assertSame('reversed_refunded', $paymentRecord['state']);
        self::assertSame(1500, $paymentRecord['gross_amount_minor']);
        self::assertSame(1500, $paymentRecord['reversed_amount_minor']);
        self::assertSame(0, $paymentRecord['net_amount_minor']);
    }

    public function test_partial_refund_keeps_payment_successful_and_reports_remaining_net_amount(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $attempt = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:reconciliation-partial-refund',
        ), $actor, 'initiate partial refund reconciliation payment');
        $payments->recordOutcome($attempt, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:reconciliation-partial-refund', 1500, 'INR',
            'evidence:reconciliation-partial-refund',
        ), $actor, 'confirm partial refund reconciliation payment');
        (new CommercialPaymentAllocationStore($this))->allocate($attempt, $invoice, 1500, $actor,
            'allocate partial refund reconciliation payment');
        $refunds = new CommercialRefundExecutionStore($this, new AcceptingCommercialExecutionOutcomeEvidenceVerifier);
        $refund = $refunds->initiate(new CommercialRefundExecutionDefinition(
            'main-portal:direct', $attempt, 400, 'INR', 'refund:reconciliation-partial-refund',
        ), $actor, 'initiate partial reconciliation refund');
        $refunds->recordOutcome($refund, 1, new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:reconciliation-partial-refund-outcome', 400, 'INR',
            'evidence:reconciliation-partial-refund-outcome',
        ), $actor, 'confirm partial reconciliation refund');

        $reconciliations = new CommercialPaymentReconciliationStore($this);
        $reconciliation = $reconciliations->reconcileInvoice(new CommercialPaymentReconciliationDefinition(
            'main-portal:direct', $invoice, 'reconciliation:partial-refund',
        ), $actor, 'reconcile partially refunded Payment');
        $report = $reconciliations->report($reconciliation);
        self::assertSame(1500, $report['successful_payment_total_minor']);
        $paymentRecords = $report['payment_records'] ?? null;
        self::assertIsArray($paymentRecords);
        self::assertCount(1, $paymentRecords);
        $paymentRecord = $paymentRecords[0] ?? null;
        self::assertIsArray($paymentRecord);
        self::assertSame('successful', $paymentRecord['state']);
        self::assertSame(1500, $paymentRecord['gross_amount_minor']);
        self::assertSame(400, $paymentRecord['reversed_amount_minor']);
        self::assertSame(1100, $paymentRecord['net_amount_minor']);
    }

    public function test_unresolved_payment_is_recorded_as_uncertain_and_replay_is_idempotent(): void
    {
        [$actor, $invoice, $payment] = $this->fixtures();
        (new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier))->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:reconciliation-uncertain',
        ), $actor, 'initiate unresolved payment');
        $reconciliations = new CommercialPaymentReconciliationStore($this);
        $definition = new CommercialPaymentReconciliationDefinition(
            'main-portal:direct', $invoice, 'reconciliation:uncertain',
        );
        $first = $reconciliations->reconcileInvoice($definition, $actor, 'record unresolved payment');
        $this->deniedOperation = 'commercial_payment_reconciliations.create';
        try {
            $reconciliations->reconcileInvoice($definition, $actor, 'deny reconciliation replay');
            self::fail('An unauthorized reconciliation replay returned the existing record.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial reconciliation creation denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        $second = $reconciliations->reconcileInvoice($definition, $actor, 'replay unresolved payment');
        self::assertSame($first->value, $second->value);
        self::assertSame('uncertain', $reconciliations->report($first)['outcome']);
    }

    public function test_unresolved_payment_on_an_unrelated_invoice_does_not_change_target_reconciliation(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $otherInvoice = (new CommercialInvoiceStore($this))->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', 'commercial-account:reconciliation-1', 'INR',
            new DateTimeImmutable('2099-01-01T00:00:00+00:00'), [[
                'line_reference' => 'line:unrelated', 'source_reference' => 'order:unrelated',
                'product_reference' => 'customer.base', 'product_version' => 1,
                'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 500,
            ]], new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture',
                'billing:fixture', 'tax:fixture'),
        ), $actor, 'create unrelated reconciliation invoice');
        (new CommercialInvoiceStore($this))->issue($otherInvoice, 1, $actor, 'issue unrelated reconciliation invoice');
        (new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier))->initiate(
            new CommercialPaymentAttemptDefinition(
                'main-portal:direct', $otherInvoice, 'method:manual', 500, 'INR', 'payment:unrelated-unresolved',
            ), $actor, 'initiate payment on unrelated invoice',
        );

        $reconciliations = new CommercialPaymentReconciliationStore($this);
        $reconciliation = $reconciliations->reconcileInvoice(new CommercialPaymentReconciliationDefinition(
            'main-portal:direct', $invoice, 'reconciliation:unaffected-by-unrelated-payment',
        ), $actor, 'reconcile target invoice only');

        self::assertSame('matched', $reconciliations->report($reconciliation)['outcome']);
        self::assertSame([], $reconciliations->report($reconciliation)['unresolved']);
    }

    public function test_pending_refund_and_chargeback_keep_payment_reconciliation_uncertain(): void
    {
        [$actor, $invoice] = $this->fixtures();
        $payments = new CommercialPaymentAttemptStore($this, new AcceptingCommercialPaymentOutcomeEvidenceVerifier);
        $payment = $payments->initiate(new CommercialPaymentAttemptDefinition(
            'main-portal:direct', $invoice, 'method:manual', 1500, 'INR', 'payment:reconciliation-reversals',
        ), $actor, 'initiate reversal reconciliation payment');
        $payments->recordOutcome($payment, 1, new CommercialPaymentOutcomeEvidence(
            CommercialPaymentAttemptState::Successful, 'provider:reconciliation-reversals', 1500, 'INR',
            'evidence:reconciliation-reversals',
        ), $actor, 'confirm reversal reconciliation payment');
        (new CommercialPaymentAllocationStore($this))->allocate($payment, $invoice, 1500, $actor,
            'allocate reversal reconciliation payment');

        $outcomes = new AcceptingCommercialExecutionOutcomeEvidenceVerifier;
        $refundStore = new CommercialRefundExecutionStore($this, $outcomes);
        $refund = $refundStore->initiate(
            new CommercialRefundExecutionDefinition('main-portal:direct', $payment, 300, 'INR',
                'refund:reconciliation-pending'), $actor, 'initiate pending reconciliation refund',
        );
        $chargeback = (new CommercialChargebackExecutionStore($this, $outcomes))->initiate(
            new CommercialChargebackExecutionDefinition('main-portal:direct', $payment, 200, 'INR',
                'chargeback:reconciliation-pending'), $actor, 'initiate pending reconciliation chargeback',
        );

        $reconciliations = new CommercialPaymentReconciliationStore($this);
        $definition = new CommercialPaymentReconciliationDefinition(
            'main-portal:direct', $invoice, 'reconciliation:pending-reversals',
        );
        $reconciliation = $reconciliations->reconcileInvoice($definition, $actor,
            'reconcile pending refund and chargeback');
        $report = $reconciliations->report($reconciliation);

        self::assertSame('uncertain', $report['outcome']);
        self::assertIsArray($report['unresolved']);
        self::assertCount(2, $report['unresolved']);
        self::assertIsArray($report['unresolved'][0]);
        self::assertIsArray($report['unresolved'][1]);
        self::assertSame(['refund_outcome_unresolved', 'chargeback_outcome_unresolved'],
            array_column($report['unresolved'], 'kind'));
        self::assertSame($refund->value, $report['unresolved'][0]['refund_execution_id']);
        self::assertSame($chargeback->value, $report['unresolved'][1]['chargeback_execution_id']);
        self::assertSame(1500, $report['allocated_total_minor']);
        self::assertSame('paid', $report['recorded_invoice_state']);
        self::assertSame($reconciliation->value, $reconciliations->reconcileInvoice($definition, $actor,
            'replay unchanged pending reversal reconciliation')->value);

        $refundStore->recordOutcome($refund, 1, new CommercialRefundExecutionOutcomeEvidence(
            CommercialRefundExecutionState::Successful, 'provider:reconciliation-refund', 300, 'INR',
            'evidence:reconciliation-refund',
        ), $actor, 'confirm reimbursement before new reconciliation');
        $this->expectExceptionMessage('Commercial reconciliation reference conflicts.');
        $reconciliations->reconcileInvoice($definition, $actor,
            'reject stale reconciliation after refund outcome changes');
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,CanonicalIdentifier} */
    private function fixtures(): array
    {
        $actor = CanonicalIdentifier::generate();
        $account = (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:reconciliation-1', 'main-portal:direct',
        ), $actor, 'register reconciliation account');
        $invoice = (new CommercialInvoiceStore($this))->createDraft(new CommercialInvoiceDefinition(
            'main-portal:direct', 'commercial-account:reconciliation-1', 'INR',
            new DateTimeImmutable('2099-01-01T00:00:00+00:00'), [[
                'line_reference' => 'line:one', 'source_reference' => 'order:reconciliation',
                'product_reference' => 'customer.base', 'product_version' => 1,
                'price_reference' => 'price:monthly', 'quantity' => 1, 'amount_minor' => 1500,
            ]], new CommercialInvoiceResponsibilityContext('seller:fixture', 'issuer:fixture',
                'billing:fixture', 'tax:fixture'),
        ), $actor, 'create reconciliation invoice');
        (new CommercialInvoiceStore($this))->issue($invoice, 1, $actor, 'issue reconciliation invoice');
        CommercialPaymentLedgerPostingTestSupport::configure($this, $actor, 'commercial-account:reconciliation-1');

        return [$actor, $invoice, $account];
    }
}
