<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use stdClass;

/** Records an immutable internal reconciliation without changing financial state. */
final readonly class CommercialPaymentReconciliationStore
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function reconcileInvoice(
        CommercialPaymentReconciliationDefinition $definition,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);

        return DB::transaction(function () use ($definition, $actor, $reason): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $invoice = DB::table('commercial_invoices')->where('id', $definition->invoice->value)
                ->lockForUpdate()->first();
            if ($invoice === null
                || $this->stringValue($this->rowValue($invoice, 'context_reference'), 'Commercial invoice context')
                    !== $definition->contextReference) {
                throw new InvalidArgumentException('Commercial reconciliation invoice is unavailable.');
            }

            // One PostgreSQL statement snapshot covers attempts, Payment rows,
            // every allocation total, and reversal states. The invoice lock
            // above excludes target allocation and payment-initiation changes;
            // the statement prevents a confirmed refund/chargeback commit from
            // being mixed with an older Payment state read.
            $source = $this->sourceSnapshot(
                $definition->contextReference,
                $definition->invoice->value,
                $this->stringValue($this->rowValue($invoice, 'commercial_account_reference'),
                    'Commercial invoice account'),
            );
            $allocations = collect($this->snapshotRows($this->rowValue($source, 'allocations'),
                'Commercial reconciliation allocations'));
            $payments = collect($this->snapshotRows($this->rowValue($source, 'payments'),
                'Commercial reconciliation payments'));
            $refundExecutions = $this->snapshotRows($this->rowValue($source, 'refunds'),
                'Commercial reconciliation refunds');
            $chargebackExecutions = $this->snapshotRows($this->rowValue($source, 'chargebacks'),
                'Commercial reconciliation chargebacks');
            $totals = [];
            $paymentById = [];
            foreach ($payments as $payment) {
                $paymentId = $this->stringValue($this->rowValue($payment, 'id'), 'Commercial payment identity');
                $paymentById[$paymentId] = $payment;
                $totals[$paymentId] = $this->rowValue($payment, 'total_allocated');
            }
            $confirmedReversalsByAttempt = [];

            $allocatedTotal = 0;
            $allocatedByPayment = [];
            $exceptions = [];
            foreach ($allocations as $allocation) {
                $allocationId = $this->stringValue($this->rowValue($allocation, 'id'),
                    'Commercial allocation identity');
                $paymentId = $this->stringValue($this->rowValue($allocation, 'payment_attempt_id'),
                    'Commercial allocation payment');
                $recordedPaymentId = $this->stringValue($this->rowValue($allocation, 'payment_id'),
                    'Commercial allocation Payment');
                $amount = $this->integerValue($this->rowValue($allocation, 'amount_minor'));
                $allocatedTotal = $this->safeAdd($allocatedTotal, $amount);
                $allocatedByPayment[$paymentId] = $this->safeAdd($allocatedByPayment[$paymentId] ?? 0, $amount);
                $payment = $paymentById[$paymentId] ?? null;
                if ($payment === null) {
                    $exceptions[] = ['kind' => 'allocation_without_payment', 'allocation_id' => $allocationId,
                        'payment_id' => $recordedPaymentId, 'payment_attempt_id' => $paymentId];

                    continue;
                }
                if (! in_array($this->stringValue($this->rowValue($payment, 'state'), 'Commercial payment state'), [
                    CommercialPaymentAttemptState::Successful->value,
                    CommercialPaymentAttemptState::ReversedRefunded->value,
                ], true)) {
                    $exceptions[] = ['kind' => 'allocation_without_successful_payment', 'allocation_id' => $allocationId,
                        'payment_id' => $recordedPaymentId, 'payment_attempt_id' => $paymentId];
                }
                if ($this->rowValue($payment, 'commercial_payment_id') !== $recordedPaymentId) {
                    $exceptions[] = ['kind' => 'allocation_payment_binding_mismatch', 'allocation_id' => $allocationId,
                        'payment_id' => $recordedPaymentId, 'payment_attempt_id' => $paymentId];
                }
                if ($amount > $this->integerValue($this->rowValue($payment, 'amount_minor'))) {
                    $exceptions[] = ['kind' => 'allocation_exceeds_payment', 'allocation_id' => $allocationId,
                        'payment_id' => $recordedPaymentId, 'payment_attempt_id' => $paymentId];
                }
            }

            $successfulTotal = 0;
            $unresolved = [];
            $observations = [];
            $paymentRecords = [];
            foreach ([
                ['refund', $refundExecutions],
                ['chargeback', $chargebackExecutions],
            ] as [$kind, $executions]) {
                foreach ($executions as $execution) {
                    $executionId = $this->stringValue($this->rowValue($execution, 'id'),
                        'Commercial '.$kind.' execution identity');
                    $state = $this->stringValue($this->rowValue($execution, 'state'),
                        'Commercial '.$kind.' execution state');
                    $amount = $this->integerValue($this->rowValue($execution, 'amount_minor'));
                    if (in_array($state, ['pending', 'processing'], true)) {
                        $unresolved[] = ['kind' => $kind.'_outcome_unresolved',
                            $kind.'_execution_id' => $executionId, 'state' => $state, 'amount_minor' => $amount];
                    } else {
                        $observations[] = ['kind' => $kind.'_execution_outcome',
                            $kind.'_execution_id' => $executionId, 'state' => $state, 'amount_minor' => $amount];
                        if ($state === 'successful') {
                            $attemptId = $this->stringValue($this->rowValue($execution, 'payment_attempt_id'),
                                'Commercial '.$kind.' payment attempt');
                            $confirmedReversalsByAttempt[$attemptId] = $this->safeAdd(
                                $confirmedReversalsByAttempt[$attemptId] ?? 0, $amount,
                            );
                        }
                    }
                }
            }
            foreach ($payments as $payment) {
                $paymentId = $this->stringValue($this->rowValue($payment, 'id'), 'Commercial payment identity');
                $state = $this->stringValue($this->rowValue($payment, 'state'), 'Commercial payment state');
                if (in_array($state, [CommercialPaymentAttemptState::Successful->value,
                    CommercialPaymentAttemptState::ReversedRefunded->value], true)) {
                    $recordedPaymentId = $this->rowValue($payment, 'commercial_payment_id');
                    if (! is_string($recordedPaymentId) || $recordedPaymentId === '') {
                        $exceptions[] = ['kind' => 'successful_attempt_without_payment',
                            'payment_attempt_id' => $paymentId];

                        continue;
                    }
                    $attemptAmount = $this->integerValue($this->rowValue($payment, 'amount_minor'));
                    $amount = $this->integerValue($this->rowValue($payment, 'commercial_payment_amount_minor'));
                    if ($amount !== $attemptAmount) {
                        $exceptions[] = ['kind' => 'payment_amount_binding_mismatch', 'payment_id' => $recordedPaymentId,
                            'payment_attempt_id' => $paymentId];
                    }
                    $paymentRecords[] = ['payment_id' => $recordedPaymentId, 'payment_attempt_id' => $paymentId,
                        'state' => $this->rowValue($payment, 'commercial_payment_state'),
                        'gross_amount_minor' => $amount,
                        'reversed_amount_minor' => $confirmedReversalsByAttempt[$paymentId] ?? 0,
                        'net_amount_minor' => max(0, $amount - ($confirmedReversalsByAttempt[$paymentId] ?? 0))];
                    if (($confirmedReversalsByAttempt[$paymentId] ?? 0) > $amount) {
                        $exceptions[] = ['kind' => 'payment_over_reversed', 'payment_id' => $recordedPaymentId,
                            'payment_attempt_id' => $paymentId,
                            'reversed_amount_minor' => $confirmedReversalsByAttempt[$paymentId],
                            'gross_amount_minor' => $amount];
                    }
                    $allocated = $this->integerValue($totals[$paymentId] ?? 0);
                    $origin = $this->rowValue($payment, 'invoice_id') === $definition->invoice->value;
                    // Attribute residual funds once, to the originating invoice.
                    $share = $allocatedByPayment[$paymentId] ?? 0;
                    if ($allocated > $amount) {
                        $exceptions[] = ['kind' => 'payment_over_allocated', 'payment_id' => $recordedPaymentId,
                            'payment_attempt_id' => $paymentId];
                    }
                    if ($origin && $allocated < $amount) {
                        $share = $this->safeAdd($share, $amount - $allocated);
                        $observations[] = ['kind' => 'successful_payment_unallocated', 'payment_id' => $recordedPaymentId,
                            'payment_attempt_id' => $paymentId,
                            'amount_minor' => $amount - $allocated];
                    }
                    $successfulTotal = $this->safeAdd($successfulTotal, $share);
                } elseif (in_array($state, [CommercialPaymentAttemptState::Initiated->value,
                    CommercialPaymentAttemptState::Processing->value], true)) {
                    $unresolved[] = ['kind' => 'payment_outcome_unresolved', 'payment_attempt_id' => $paymentId,
                        'state' => $state];
                }
            }

            $total = $this->integerValue($this->rowValue($invoice, 'total_minor'));
            if ($allocatedTotal > $total) {
                $exceptions[] = ['kind' => 'invoice_over_allocated', 'allocated_minor' => $allocatedTotal,
                    'invoice_total_minor' => $total];
            }
            $currentState = CommercialInvoiceState::from($this->stringValue($this->rowValue($invoice, 'state'),
                'Commercial invoice state'));
            if (in_array($currentState, [CommercialInvoiceState::Open, CommercialInvoiceState::PartiallyPaid,
                CommercialInvoiceState::Paid, CommercialInvoiceState::PastDue], true) && $allocatedTotal <= $total) {
                $dueAt = $this->stringValue($this->rowValue($invoice, 'due_at'), 'Commercial invoice due time');
                $expectedState = $allocatedTotal >= $total
                    ? CommercialInvoiceState::Paid
                    : (CarbonImmutable::now()->gte(CarbonImmutable::parse($dueAt))
                        ? CommercialInvoiceState::PastDue
                        : ($allocatedTotal > 0 ? CommercialInvoiceState::PartiallyPaid : CommercialInvoiceState::Open));
                if ($currentState !== $expectedState) {
                    $exceptions[] = ['kind' => 'invoice_state_balance_mismatch',
                        'recorded_state' => $currentState->value, 'derived_state' => $expectedState->value];
                }
            }
            $outcome = $exceptions !== [] ? CommercialReconciliationOutcome::Exception
                : ($unresolved !== [] ? CommercialReconciliationOutcome::Uncertain : CommercialReconciliationOutcome::Matched);
            $report = ['invoice_id' => $definition->invoice->value, 'context_reference' => $definition->contextReference,
                'invoice_total_minor' => $total, 'successful_payment_total_minor' => $successfulTotal,
                'payment_records' => $paymentRecords,
                'allocated_total_minor' => $allocatedTotal, 'recorded_invoice_state' => $currentState->value,
                'outcome' => $outcome->value, 'exceptions' => $exceptions, 'unresolved' => $unresolved,
                'observations' => $observations];
            $sourceFingerprint = hash('sha256', $this->encode([
                'allocation_totals' => $this->sortedTotals($totals),
                'invoice_revision' => $this->integerValue($this->rowValue($invoice, 'revision')),
                'payments' => array_map(fn (object $payment): array => [
                    'id' => $this->rowValue($payment, 'id'),
                    'commercial_payment_id' => $this->rowValue($payment, 'commercial_payment_id'),
                    'commercial_payment_state' => $this->rowValue($payment, 'commercial_payment_state'),
                    'commercial_payment_amount_minor' => $this->rowValue($payment, 'commercial_payment_amount_minor'),
                    'revision' => $this->rowValue($payment, 'revision'),
                    'state' => $this->rowValue($payment, 'state'), 'amount_minor' => $this->rowValue($payment, 'amount_minor'),
                ], $payments->all()),
                'allocations' => array_map(fn (object $allocation): array => [
                    'id' => $this->rowValue($allocation, 'id'), 'payment_id' => $this->rowValue($allocation, 'payment_id'),
                    'payment_attempt_id' => $this->rowValue($allocation, 'payment_attempt_id'),
                    'amount_minor' => $this->rowValue($allocation, 'amount_minor'),
                ], $allocations->all()),
                'refund_executions' => array_map(fn (object $execution): array => [
                    'id' => $this->rowValue($execution, 'id'),
                    'payment_attempt_id' => $this->rowValue($execution, 'payment_attempt_id'),
                    'amount_minor' => $this->rowValue($execution, 'amount_minor'),
                    'state' => $this->rowValue($execution, 'state'),
                    'revision' => $this->rowValue($execution, 'revision'),
                ], $refundExecutions),
                'chargeback_executions' => array_map(fn (object $execution): array => [
                    'id' => $this->rowValue($execution, 'id'),
                    'payment_attempt_id' => $this->rowValue($execution, 'payment_attempt_id'),
                    'amount_minor' => $this->rowValue($execution, 'amount_minor'),
                    'state' => $this->rowValue($execution, 'state'),
                    'revision' => $this->rowValue($execution, 'revision'),
                ], $chargebackExecutions),
            ]));

            $this->lock('commercial-reconciliation:'.$definition->contextReference.':'.$definition->reconciliationReference);
            $existing = DB::table('commercial_payment_reconciliations')
                ->where('context_reference', $definition->contextReference)
                ->where('reconciliation_reference', $definition->reconciliationReference)->first();
            if ($existing !== null) {
                if ($this->stringValue($this->rowValue($existing, 'invoice_id'), 'Commercial reconciliation invoice')
                        !== $definition->invoice->value
                    || $this->stringValue($this->rowValue($existing, 'source_fingerprint'),
                        'Commercial reconciliation source') !== $sourceFingerprint) {
                    throw new InvalidArgumentException('Commercial reconciliation reference conflicts.');
                }

                $reconciliation = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                    'Commercial reconciliation identity'));
                $report['reconciliation_id'] = $reconciliation->value;
                $this->authority->verify('commercial_payment_reconciliations.create', $actor, [], $report, $reason);

                return $reconciliation;
            }
            $id = CanonicalIdentifier::generate();
            $report['reconciliation_id'] = $id->value;
            $this->authority->verify('commercial_payment_reconciliations.create', $actor, [], $report, $reason);
            DB::table('commercial_payment_reconciliations')->insert([
                'id' => $id->value, 'context_reference' => $definition->contextReference,
                'invoice_id' => $definition->invoice->value, 'reconciliation_reference' => $definition->reconciliationReference,
                'outcome' => $outcome->value, 'source_fingerprint' => $sourceFingerprint,
                'report' => $this->encode($report), 'actor_reference' => $actor->value, 'reason' => $reason,
                'created_at' => now(),
            ]);
            DB::table('commercial_payment_reconciliation_history')->insert([
                'id' => CanonicalIdentifier::generate()->value, 'reconciliation_id' => $id->value,
                'outcome' => $outcome->value, 'source_fingerprint' => $sourceFingerprint,
                'report' => $this->encode($report), 'actor_reference' => $actor->value, 'reason' => $reason,
                'recorded_at' => now(),
            ]);

            return $id;
        }, 3);
    }

    /** @return array<string,mixed> */
    public function report(CanonicalIdentifier $reconciliation): array
    {
        $row = DB::table('commercial_payment_reconciliations')->where('id', $reconciliation->value)->first();
        if ($row === null) {
            throw new InvalidArgumentException('Commercial reconciliation is unavailable.');
        }
        $report = $this->rowValue($row, 'report');
        if (! is_string($report)) {
            throw new InvalidArgumentException('Commercial reconciliation report is unavailable.');
        }
        try {
            $decoded = json_decode($report, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial reconciliation report is unavailable.', previous: $exception);
        }

        return $this->associativeReport($decoded);
    }

    private function sourceSnapshot(string $contextReference, string $invoiceId, string $accountReference): object
    {
        $rows = DB::select(<<<'SQL'
WITH target_allocations AS MATERIALIZED (
    SELECT id, payment_id, payment_attempt_id, invoice_id, amount_minor
    FROM commercial_payment_allocations
    WHERE invoice_id = ?
),
related_attempt_ids AS MATERIALIZED (
    SELECT id
    FROM commercial_payment_attempts
    WHERE context_reference = ? AND invoice_id = ?
    UNION
    SELECT payment_attempt_id FROM target_allocations
),
payment_snapshot AS MATERIALIZED (
    SELECT attempts.id, attempts.context_reference, attempts.invoice_id,
           attempts.state, attempts.amount_minor, attempts.revision,
           recorded_payments.id AS commercial_payment_id,
           recorded_payments.state AS commercial_payment_state,
           recorded_payments.amount_minor AS commercial_payment_amount_minor,
           COALESCE((
               SELECT SUM(all_allocations.amount_minor)
               FROM commercial_payment_allocations AS all_allocations
               WHERE all_allocations.payment_id = recorded_payments.id
           ), 0) AS total_allocated
    FROM commercial_payment_attempts AS attempts
    LEFT JOIN commercial_payments AS recorded_payments
      ON recorded_payments.payment_attempt_id = attempts.id
    JOIN commercial_invoices AS payment_invoices ON payment_invoices.id = attempts.invoice_id
    WHERE attempts.id IN (SELECT id FROM related_attempt_ids)
      AND attempts.context_reference = ?
      AND payment_invoices.context_reference = ?
      AND payment_invoices.commercial_account_reference = ?
),
refund_snapshot AS MATERIALIZED (
    SELECT id, payment_attempt_id, amount_minor, state, revision
    FROM commercial_refund_executions
    WHERE context_reference = ?
      AND payment_attempt_id IN (SELECT id FROM related_attempt_ids)
),
chargeback_snapshot AS MATERIALIZED (
    SELECT id, payment_attempt_id, amount_minor, state, revision
    FROM commercial_chargeback_executions
    WHERE context_reference = ?
      AND payment_attempt_id IN (SELECT id FROM related_attempt_ids)
)
SELECT
    COALESCE((SELECT jsonb_agg(to_jsonb(snapshot) ORDER BY snapshot.id) FROM target_allocations AS snapshot), '[]'::jsonb) AS allocations,
    COALESCE((SELECT jsonb_agg(to_jsonb(snapshot) ORDER BY snapshot.id) FROM payment_snapshot AS snapshot), '[]'::jsonb) AS payments,
    COALESCE((SELECT jsonb_agg(to_jsonb(snapshot) ORDER BY snapshot.id) FROM refund_snapshot AS snapshot), '[]'::jsonb) AS refunds,
    COALESCE((SELECT jsonb_agg(to_jsonb(snapshot) ORDER BY snapshot.id) FROM chargeback_snapshot AS snapshot), '[]'::jsonb) AS chargebacks
SQL, [
            $invoiceId,
            $contextReference,
            $invoiceId,
            $contextReference,
            $contextReference,
            $accountReference,
            $contextReference,
            $contextReference,
        ]);

        if (! isset($rows[0]) || ! is_object($rows[0])) {
            throw new InvalidArgumentException('Commercial reconciliation source snapshot is unavailable.');
        }

        return $rows[0];
    }

    /** @return list<stdClass> */
    private function snapshotRows(mixed $value, string $label): array
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException($label.' are unavailable.');
        }
        try {
            $decoded = json_decode($value, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException($label.' are unavailable.', previous: $exception);
        }
        if (! is_array($decoded) || ! array_is_list($decoded)) {
            throw new InvalidArgumentException($label.' are unavailable.');
        }
        foreach ($decoded as $row) {
            if (! $row instanceof stdClass) {
                throw new InvalidArgumentException($label.' are unavailable.');
            }
        }

        return $decoded;
    }

    /** @return array<string,mixed> */
    private function associativeReport(mixed $value): array
    {
        if (! is_array($value)) {
            throw new InvalidArgumentException('Commercial reconciliation report is unavailable.');
        }

        $report = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial reconciliation report is unavailable.');
            }
            $report[$key] = $item;
        }

        return $report;
    }

    /** @param array<string,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial reconciliation report is unavailable.', previous: $exception);
        }
    }

    private function lock(string $key): void
    {
        DB::select('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$key]);
    }

    private function requireReason(string $reason): void
    {
        if (! mb_check_encoding($reason, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial reconciliation reason is unavailable.');
        }
    }

    private function rowValue(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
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
            throw new InvalidArgumentException('Commercial reconciliation amount exceeds supported precision.');
        }

        return $left + $right;
    }

    /** @param array<string,mixed> $totals
     * @return array<string,mixed>
     */
    private function sortedTotals(array $totals): array
    {
        ksort($totals);

        return $totals;
    }
}
