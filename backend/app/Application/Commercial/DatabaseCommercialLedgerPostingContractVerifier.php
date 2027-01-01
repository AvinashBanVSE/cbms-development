<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Verifies payment-allocation evidence against one active governed posting mapping. */
final readonly class DatabaseCommercialLedgerPostingContractVerifier implements CommercialLedgerPostingContractVerifier
{
    public function verifyOriginal(CommercialLedgerPostingDefinition $posting): void
    {
        if ($posting->currencyCode !== 'INR') {
            throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
        }

        $allocation = DB::table('commercial_payment_allocations as allocations')
            ->join('commercial_invoices as invoices', 'invoices.id', '=', 'allocations.invoice_id')
            ->where('allocations.id', $posting->sourceEventReference)
            ->where('invoices.commercial_account_reference', $posting->contextReference)
            ->where('invoices.currency', $posting->currencyCode)
            ->first([
                'allocations.id', 'allocations.payment_id', 'allocations.payment_attempt_id',
                'allocations.invoice_id', 'allocations.amount_minor', 'allocations.created_at',
            ]);
        if ($allocation === null) {
            throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
        }

        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_ALLOCATED)
            ->whereRaw("payload->>'allocation_id' = ?", [$posting->sourceEventReference])
            ->get(['payload', 'created_at']);
        $event = $events->count() === 1 ? $events->first() : null;
        if (! $event instanceof \stdClass) {
            throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
        }

        $payload = json_decode($this->stringValue($event->payload), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || array_is_list($payload)) {
            throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
        }
        $actualPayload = [];
        foreach ($payload as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
            }
            $actualPayload[$key] = $value;
        }
        $expectedPayload = [
            'allocation_id' => $this->stringValue($allocation->id),
            'payment_id' => $this->stringValue($allocation->payment_id),
            'attempt_id' => $this->stringValue($allocation->payment_attempt_id),
            'invoice_id' => $this->stringValue($allocation->invoice_id),
        ];
        if ($this->canonicalPayload($actualPayload) !== $this->canonicalPayload($expectedPayload)
            || CommercialInstant::encode(CarbonImmutable::parse($this->stringValue($event->created_at)))
                !== CommercialInstant::encode($posting->eventAt)
            || CarbonImmutable::parse($this->stringValue($event->created_at))
                < CarbonImmutable::parse($this->stringValue($allocation->created_at))) {
            throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
        }

        $templates = DB::table('commercial_ledger_posting_templates')
            ->where('context_reference', $posting->contextReference)
            ->where('source_event', CommercialEventContracts::PAYMENT_ALLOCATED)
            ->where('currency_code', $posting->currencyCode)
            ->where('effective_from', '<=', CommercialInstant::encode($posting->effectiveAt))
            ->where(function (Builder $query) use ($posting): void {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>', CommercialInstant::encode($posting->effectiveAt));
            })->get([
                'debit_line_reference', 'debit_account_reference',
                'credit_line_reference', 'credit_account_reference',
            ]);
        $template = $templates->count() === 1 ? $templates->first() : null;
        if (! $template instanceof \stdClass || count($posting->entries) !== 2) {
            throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
        }

        $entries = [];
        foreach ($posting->entries as $entry) {
            $entries[$entry['side']] = $entry;
        }
        $amount = $this->integerValue($allocation->amount_minor);
        $debit = $entries[CommercialLedgerEntrySide::Debit->value] ?? null;
        $credit = $entries[CommercialLedgerEntrySide::Credit->value] ?? null;
        if ($debit === null || $credit === null
            || $debit['line_reference'] !== $template->debit_line_reference
            || $debit['account_reference'] !== $template->debit_account_reference
            || $credit['line_reference'] !== $template->credit_line_reference
            || $credit['account_reference'] !== $template->credit_account_reference
            || $debit['amount_minor'] !== $amount || $credit['amount_minor'] !== $amount) {
            throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
        }
    }

    public function verifyCorrection(CommercialLedgerCorrectionDefinition $correction): void
    {
        $posting = $correction->posting;
        if ($correction->journalKind !== 'reversal' || $posting->currencyCode !== 'INR') {
            throw new InvalidArgumentException('Commercial ledger correction posting contract is unavailable.');
        }

        $original = DB::table('commercial_ledger_journals')
            ->where('id', $correction->originalJournal->value)
            ->where('context_reference', $posting->contextReference)
            ->where('currency_code', $posting->currencyCode)
            ->where('journal_kind', 'original')->where('state', 'posted')
            ->first(['source_event_reference']);
        if ($original === null) {
            throw new InvalidArgumentException('Commercial ledger correction posting contract is unavailable.');
        }

        $allocation = DB::table('commercial_payment_allocations as allocations')
            ->join('commercial_invoices as invoices', 'invoices.id', '=', 'allocations.invoice_id')
            ->where('allocations.id', $original->source_event_reference)
            ->where('invoices.commercial_account_reference', $posting->contextReference)
            ->where('invoices.currency', $posting->currencyCode)
            ->first(['allocations.payment_id', 'allocations.payment_attempt_id', 'invoices.context_reference']);
        if ($allocation === null || ! DB::table('commercial_payments')
            ->where('id', $allocation->payment_id)
            ->where('state', CommercialPaymentAttemptState::ReversedRefunded->value)->exists()) {
            throw new InvalidArgumentException('Commercial ledger correction posting contract is unavailable.');
        }

        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$posting->sourceEventReference])
            ->get(['payload', 'created_at']);
        $event = $events->count() === 1 ? $events->first() : null;
        if (! $event instanceof \stdClass) {
            throw new InvalidArgumentException('Commercial ledger correction posting contract is unavailable.');
        }

        $payload = json_decode($this->stringValue($event->payload), true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($payload) || array_is_list($payload)
            || ! in_array($payload['execution_kind'] ?? null, ['refund', 'chargeback'], true)) {
            throw new InvalidArgumentException('Commercial ledger correction posting contract is unavailable.');
        }
        $actualPayload = [];
        foreach ($payload as $key => $value) {
            if (! is_string($key) || ! is_string($value)) {
                throw new InvalidArgumentException('Commercial ledger correction posting contract is unavailable.');
            }
            $actualPayload[$key] = $value;
        }
        $executionTable = $payload['execution_kind'] === 'refund'
            ? 'commercial_refund_executions' : 'commercial_chargeback_executions';
        $execution = DB::table($executionTable)->where('id', $posting->sourceEventReference)
            ->where('context_reference', $allocation->context_reference)
            ->where('payment_attempt_id', $allocation->payment_attempt_id)
            ->where('state', 'successful')->exists();
        $expectedPayload = [
            'payment_id' => $this->stringValue($allocation->payment_id),
            'execution_id' => $posting->sourceEventReference,
            'execution_kind' => $payload['execution_kind'],
        ];
        if (! $execution || $this->canonicalPayload($actualPayload) !== $this->canonicalPayload($expectedPayload)
            || CommercialInstant::encode(CarbonImmutable::parse($this->stringValue($event->created_at)))
                !== CommercialInstant::encode($posting->eventAt)) {
            throw new InvalidArgumentException('Commercial ledger correction posting contract is unavailable.');
        }
    }

    private function stringValue(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (string) (int) $value === $value) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Commercial ledger source-event posting contract is unavailable.');
    }

    /** @param array<string,mixed> $payload */
    private function canonicalPayload(array $payload): string
    {
        ksort($payload);

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
