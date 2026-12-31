<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Rechecks invoice balance and in-flight collection holds under the invoice lock. */
final readonly class DatabaseCommercialPaymentExecutionAdmission implements CommercialPaymentExecutionAdmission
{
    public function assertEligible(CommercialPaymentOutcomeBinding $binding): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Commercial payment execution admission requires a locked transaction.');
        }
        $invoice = DB::table('commercial_invoices')->where('id', $binding->invoiceReference)->lockForUpdate()->first();
        if ($invoice === null
            || $invoice->context_reference !== $binding->contextReference
            || $invoice->commercial_account_reference !== $binding->commercialAccountReference
            || $invoice->currency !== $binding->currency
            || ! in_array($invoice->state, [CommercialInvoiceState::Open->value,
                CommercialInvoiceState::PastDue->value, CommercialInvoiceState::PartiallyPaid->value], true)) {
            throw new InvalidArgumentException('Commercial payment invoice is no longer eligible for collection.');
        }

        $invoiceTotal = $this->integerValue($invoice->total_minor);
        $allocatedToInvoice = $this->integerValue(DB::table('commercial_payment_allocations')
            ->where('invoice_id', $binding->invoiceReference)->sum('amount_minor'));
        if ($allocatedToInvoice > $invoiceTotal) {
            throw new InvalidArgumentException('Commercial payment invoice balance is unavailable.');
        }
        $outstanding = $invoiceTotal - $allocatedToInvoice;
        $holds = $this->integerValue(DB::table('commercial_payment_attempts')
            ->where('invoice_id', $binding->invoiceReference)->where('context_reference', $binding->contextReference)
            ->where('state', CommercialPaymentAttemptState::Processing->value)
            ->where('id', '<>', $binding->attemptReference)->sum('amount_minor'));
        foreach (DB::table('commercial_payment_attempts')
            ->where('invoice_id', $binding->invoiceReference)->where('context_reference', $binding->contextReference)
            ->where('state', CommercialPaymentAttemptState::Successful->value)
            ->where('id', '<>', $binding->attemptReference)->orderBy('id')->get(['id', 'amount_minor']) as $attempt) {
            $allocatedFromAttempt = $this->integerValue(DB::table('commercial_payment_allocations')
                ->where('payment_attempt_id', $attempt->id)->sum('amount_minor'));
            $gross = $this->integerValue($attempt->amount_minor);
            $confirmedRefunds = $this->integerValue(DB::table('commercial_refund_executions')
                ->where('payment_attempt_id', $attempt->id)->where('state', 'successful')->sum('amount_minor'));
            $confirmedChargebacks = $this->integerValue(DB::table('commercial_chargeback_executions')
                ->where('payment_attempt_id', $attempt->id)->where('state', 'successful')->sum('amount_minor'));
            $confirmedReversals = $this->safeAdd($confirmedRefunds, $confirmedChargebacks);
            if ($confirmedReversals > $gross) {
                throw new InvalidArgumentException('Commercial payment reversal total is unavailable.');
            }
            $netGross = $gross - $confirmedReversals;
            if ($allocatedFromAttempt > $gross) {
                throw new InvalidArgumentException('Commercial payment reservation is unavailable.');
            }
            $holds = $this->safeAdd($holds, max(0, $netGross - $allocatedFromAttempt));
        }
        if ($binding->amountMinor > $outstanding || $holds > $outstanding - $binding->amountMinor) {
            throw new InvalidArgumentException('Commercial payment amount exceeds the currently available invoice balance.');
        }
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }

    private function safeAdd(int $left, int $right): int
    {
        if ($right > PHP_INT_MAX - $left) {
            throw new InvalidArgumentException('Commercial payment reservation exceeds supported precision.');
        }

        return $left + $right;
    }
}
