<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Atomically allocates successful payment funds across compatible invoices. */
final readonly class CommercialPaymentAllocationStore
{
    public function __construct(private AuthorityChangeGuard $authority) {}

    public function allocate(
        CanonicalIdentifier $attempt,
        CanonicalIdentifier $invoice,
        int $amountMinor,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $this->requireReason($reason);
        if ($amountMinor < 1) {
            throw new InvalidArgumentException('Commercial payment allocation amount is unavailable.');
        }

        $work = function () use ($attempt, $invoice, $amountMinor, $actor, $reason): CanonicalIdentifier {
            return DB::transaction(function () use ($attempt, $invoice, $amountMinor, $actor, $reason): CanonicalIdentifier {
                SecurityChangeFence::acquire();
                $attemptRow = DB::table('commercial_payment_attempts')->where('id', $attempt->value)
                    ->lockForUpdate()->first();
                $invoiceRow = DB::table('commercial_invoices')->where('id', $invoice->value)->lockForUpdate()->first();
                if ($attemptRow === null || $invoiceRow === null) {
                    throw new InvalidArgumentException('Commercial payment allocation is unavailable.');
                }
                $paymentRow = DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)
                    ->sharedLock()->first();
                if ($paymentRow === null || $paymentRow->context_reference !== $attemptRow->context_reference
                    || $paymentRow->invoice_id !== $attemptRow->invoice_id
                    || $paymentRow->method_reference !== $attemptRow->method_reference
                    || $paymentRow->currency !== $attemptRow->currency
                    || $this->integerValue($paymentRow->amount_minor) !== $this->integerValue($attemptRow->amount_minor)) {
                    throw new InvalidArgumentException('Commercial payment allocation Payment binding is unavailable.');
                }
                $existing = DB::table('commercial_payment_allocations')
                    ->where('payment_attempt_id', $attempt->value)->where('invoice_id', $invoice->value)->first();
                if ($existing !== null) {
                    if ($this->integerValue($this->rowValue($existing, 'amount_minor')) !== $amountMinor
                        || $this->stringValue($this->rowValue($existing, 'payment_id'), 'Commercial allocation Payment')
                            !== $paymentRow->id) {
                        throw new InvalidArgumentException('Commercial payment attempt is already allocated.');
                    }

                    $allocation = CanonicalIdentifier::fromString($this->stringValue($this->rowValue($existing, 'id'),
                        'Commercial payment allocation identity'));
                    $this->authority->verify('commercial_payment_allocations.create', $actor, [], [
                        'context_reference' => $this->stringValue($this->rowValue($invoiceRow, 'context_reference'),
                            'Commercial invoice context'),
                        'commercial_account_reference' => $this->stringValue($this->rowValue($invoiceRow,
                            'commercial_account_reference'), 'Commercial invoice account'),
                        'payment_invoice_id' => $this->stringValue($this->rowValue($attemptRow, 'invoice_id'),
                            'Commercial payment invoice'),
                        'allocation_id' => $allocation->value,
                        'payment_id' => $paymentRow->id,
                        'payment_attempt_id' => $attempt->value,
                        'invoice_id' => $invoice->value,
                        'amount_minor' => $amountMinor,
                        'state' => $this->stringValue($this->rowValue($invoiceRow, 'state'), 'Commercial invoice state'),
                    ], $reason);

                    return $allocation;
                }
                $originInvoice = DB::table('commercial_invoices')
                    ->where('id', $attemptRow->invoice_id)->first();
                if ($originInvoice === null
                    || $this->stringValue($this->rowValue($attemptRow, 'state'), 'Commercial payment state')
                        !== CommercialPaymentAttemptState::Successful->value
                    || $attemptRow->context_reference !== $invoiceRow->context_reference
                    || $attemptRow->currency !== $invoiceRow->currency
                    || $originInvoice->commercial_account_reference !== $invoiceRow->commercial_account_reference
                    || $originInvoice->context_reference !== $invoiceRow->context_reference
                    || $originInvoice->currency !== $invoiceRow->currency
                    || ! $this->responsibilityMatches($originInvoice, $invoiceRow)) {
                    throw new InvalidArgumentException('Commercial payment allocation is unavailable.');
                }
                $prior = DB::table('commercial_payment_allocations')->where('payment_attempt_id', $attempt->value);
                $used = $this->integerValue($prior->sum('amount_minor'));
                if ($amountMinor > $this->integerValue($this->rowValue($attemptRow, 'amount_minor')) - $used
                    || ! in_array($this->stringValue($this->rowValue($invoiceRow, 'state'), 'Commercial invoice state'),
                        [CommercialInvoiceState::Open->value, CommercialInvoiceState::PastDue->value,
                            CommercialInvoiceState::PartiallyPaid->value], true)) {
                    throw new InvalidArgumentException('Commercial payment allocation is unavailable.');
                }
                $allocated = $this->integerValue(DB::table('commercial_payment_allocations')
                    ->where('invoice_id', $invoice->value)->sum('amount_minor'));
                $total = $this->integerValue($this->rowValue($invoiceRow, 'total_minor'));
                if ($amountMinor > PHP_INT_MAX - $allocated || $allocated + $amountMinor > $total) {
                    throw new InvalidArgumentException('Commercial invoice allocation exceeds its payable total.');
                }

                $id = CanonicalIdentifier::generate();
                $due = CarbonImmutable::parse($this->stringValue($invoiceRow->due_at, 'Commercial invoice due time'));
                $nextState = $allocated + $amountMinor === $total
                    ? CommercialInvoiceState::Paid
                    : (CarbonImmutable::now()->gte($due) ? CommercialInvoiceState::PastDue : CommercialInvoiceState::PartiallyPaid);
                $snapshot = ['context_reference' => $invoiceRow->context_reference,
                    'commercial_account_reference' => $invoiceRow->commercial_account_reference,
                    'payment_invoice_id' => $attemptRow->invoice_id, 'allocation_id' => $id->value,
                    'payment_id' => $paymentRow->id, 'payment_attempt_id' => $attempt->value,
                    'invoice_id' => $invoice->value, 'amount_minor' => $amountMinor, 'state' => $nextState->value];
                $this->authority->verify('commercial_payment_allocations.create', $actor, [], $snapshot, $reason);
                DB::table('commercial_payment_allocations')->insert([
                    'id' => $id->value, 'payment_id' => $paymentRow->id,
                    'payment_attempt_id' => $attempt->value, 'invoice_id' => $invoice->value,
                    'amount_minor' => $amountMinor, 'actor_reference' => $actor->value, 'reason' => $reason,
                    'created_at' => now(),
                ]);
                DB::table('commercial_invoice_allocations_history')->insert([
                    'id' => CanonicalIdentifier::generate()->value, 'invoice_id' => $invoice->value,
                    'allocation_id' => $id->value, 'state' => $nextState->value, 'actor_reference' => $actor->value,
                    'reason' => $reason, 'snapshot' => $this->encode($snapshot), 'recorded_at' => now(),
                ]);
                $revision = $this->integerValue($this->rowValue($invoiceRow, 'revision')) + 1;
                DB::table('commercial_invoices')->where('id', $invoice->value)->update([
                    'state' => $nextState->value, 'revision' => $revision, 'actor_reference' => $actor->value,
                    'reason' => $reason, 'updated_at' => now(),
                ]);
                DB::table('commercial_invoice_history')->insert([
                    'id' => CanonicalIdentifier::generate()->value, 'invoice_id' => $invoice->value,
                    'revision' => $revision, 'state' => $nextState->value, 'actor_reference' => $actor->value,
                    'reason' => $reason, 'snapshot' => $this->encode($snapshot), 'recorded_at' => now(),
                ]);

                return $id;
            }, 3);
        };
        $execution = app(ExecutionTransaction::class);
        $result = $execution->execute(
            'commercial',
            'commercial.payment.allocation.create',
            'payment:'.$attempt->value,
            'invoice:'.$invoice->value,
            hash('sha256', json_encode([$attempt->value, $invoice->value, $amountMinor], JSON_THROW_ON_ERROR)),
            $actor->value,
            function (string $executionAttempt) use ($work, $execution, $attempt, $invoice, $actor, $reason): string {
                $allocation = $work();
                $payment = DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)
                    ->sharedLock()->first();
                if ($payment === null) {
                    throw new InvalidArgumentException('Commercial payment allocation Payment is unavailable for event capture.');
                }
                $execution->recordEvent($executionAttempt, CommercialEventContracts::PAYMENT_ALLOCATED, 'commercial', [
                    'allocation_id' => $allocation->value,
                    'payment_id' => $this->stringValue($this->rowValue($payment, 'id'), 'Commercial Payment identity'),
                    'attempt_id' => $attempt->value,
                    'invoice_id' => $invoice->value,
                ]);
                $this->postLedgerAllocation($allocation, $actor, $reason);

                return $allocation->value;
            },
            onCommittedReplay: function () use ($work, $attempt, $invoice, $actor, $reason): void {
                $allocation = $work();
                $this->assertAllocationEvent($allocation, $attempt, $invoice);
                $this->postLedgerAllocation($allocation, $actor, $reason);
            },
        );

        return CanonicalIdentifier::fromString($result);
    }

    private function postLedgerAllocation(CanonicalIdentifier $allocation, CanonicalIdentifier $actor, string $reason): void
    {
        $contracts = new DatabaseCommercialLedgerPostingContractVerifier;
        $ledger = new CommercialLedgerStore($this->authority, $contracts);
        (new CommercialPaymentAllocationLedgerPostingService($ledger, $contracts))
            ->postAllocation($allocation, $actor, $reason);
    }

    private function assertAllocationEvent(
        CanonicalIdentifier $allocation,
        CanonicalIdentifier $attempt,
        CanonicalIdentifier $invoice,
    ): void {
        $payment = DB::table('commercial_payments')->where('payment_attempt_id', $attempt->value)->first();
        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_ALLOCATED)
            ->whereRaw("payload->>'allocation_id' = ?", [$allocation->value])->get(['payload']);
        $event = $events->count() === 1 ? $events->first() : null;
        if ($payment === null || $event === null) {
            throw new InvalidArgumentException('Commercial payment allocation event is unavailable.');
        }
        $payload = json_decode($this->stringValue($event->payload, 'Commercial allocation event payload'),
            true, 512, JSON_THROW_ON_ERROR);
        if ($payload !== [
            'allocation_id' => $allocation->value,
            'payment_id' => $this->stringValue($this->rowValue($payment, 'id'), 'Commercial Payment identity'),
            'attempt_id' => $attempt->value,
            'invoice_id' => $invoice->value,
        ]) {
            throw new InvalidArgumentException('Commercial payment allocation event is unavailable.');
        }
    }

    private function requireReason(string $reason): void
    {
        if (! mb_check_encoding($reason, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Commercial payment allocation reason is unavailable.');
        }
    }

    /** @param array<string,mixed> $value */
    private function encode(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial payment allocation snapshot is unavailable.', previous: $exception);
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

    private function responsibilityMatches(object $origin, object $target): bool
    {
        foreach (['seller_reference', 'issuer_reference', 'billing_party_reference', 'tax_context_reference'] as $field) {
            $left = $this->rowValue($origin, $field);
            $right = $this->rowValue($target, $field);
            if (! is_string($left) || ! is_string($right) || $left !== $right) {
                return false;
            }
        }

        return true;
    }
}
