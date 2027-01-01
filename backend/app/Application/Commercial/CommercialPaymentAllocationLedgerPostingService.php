<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Builds and posts the governed ledger entry for one durable payment allocation. */
final readonly class CommercialPaymentAllocationLedgerPostingService
{
    public function __construct(
        private CommercialLedgerStore $ledger,
        private CommercialLedgerPostingContractVerifier $contracts,
    ) {}

    public function postAllocation(
        CanonicalIdentifier $allocation,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $record = DB::table('commercial_payment_allocations as allocations')
            ->join('commercial_invoices as invoices', 'invoices.id', '=', 'allocations.invoice_id')
            ->where('allocations.id', $allocation->value)
            ->first([
                'allocations.id', 'allocations.amount_minor', 'allocations.created_at',
                'invoices.commercial_account_reference', 'invoices.currency',
            ]);
        if ($record === null || $record->currency !== 'INR') {
            throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
        }
        $amount = $this->integerValue($record->amount_minor);
        $event = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_ALLOCATED)
            ->whereRaw("payload->>'allocation_id' = ?", [$allocation->value])
            ->get(['created_at']);
        $eventRow = $event->count() === 1 ? $event->first() : null;
        if (! $eventRow instanceof \stdClass) {
            throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
        }
        $eventAt = CarbonImmutable::parse($this->stringValue($eventRow->created_at));
        if ($eventAt < CarbonImmutable::parse($this->stringValue($record->created_at))) {
            throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
        }
        $context = $this->stringValue($record->commercial_account_reference);
        $existing = DB::table('commercial_ledger_journals')->where('context_reference', $context)
            ->where('source_event_reference', $allocation->value)->where('journal_kind', 'original')
            ->where('state', 'posted')->first(['idempotency_key', 'snapshot']);
        if ($existing !== null) {
            $definition = $this->storedPosting($existing->snapshot);
            if ($definition->sourceEventReference !== $allocation->value
                || $definition->contextReference !== $context
                || $definition->idempotencyKey !== 'payment-allocation-ledger:'.$allocation->value) {
                throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
            }
            $this->contracts->verifyOriginal($definition);

            return $this->ledger->post($definition, $actor, $reason);
        }

        $template = DB::table('commercial_ledger_posting_templates')
            ->where('context_reference', $context)
            ->where('source_event', CommercialEventContracts::PAYMENT_ALLOCATED)
            ->where('currency_code', 'INR')
            ->where('effective_from', '<=', CommercialInstant::encode($eventAt))
            ->where(function (Builder $query) use ($eventAt): void {
                $query->whereNull('effective_until')
                    ->orWhere('effective_until', '>', CommercialInstant::encode($eventAt));
            })->get([
                'debit_line_reference', 'debit_account_reference',
                'credit_line_reference', 'credit_account_reference',
            ]);
        $mapping = $template->count() === 1 ? $template->first() : null;
        if (! $mapping instanceof \stdClass) {
            throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
        }

        $periods = DB::table('commercial_ledger_periods')
            ->where('context_reference', $context)->where('state', 'open')
            ->where('starts_at', '<=', CommercialInstant::encode($eventAt))
            ->where('ends_at', '>', CommercialInstant::encode($eventAt))
            ->get(['stable_reference']);
        $period = $periods->count() === 1 ? $periods->first() : null;
        if (! $period instanceof \stdClass) {
            throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
        }

        return $this->ledger->post(new CommercialLedgerPostingDefinition(
            $context,
            $this->stringValue($period->stable_reference),
            'INR',
            $allocation->value,
            'payment-allocation-ledger:'.$allocation->value,
            $eventAt,
            $eventAt,
            [
                [
                    'line_reference' => $this->stringValue($mapping->debit_line_reference),
                    'account_reference' => $this->stringValue($mapping->debit_account_reference),
                    'side' => CommercialLedgerEntrySide::Debit->value,
                    'amount_minor' => $amount,
                ],
                [
                    'line_reference' => $this->stringValue($mapping->credit_line_reference),
                    'account_reference' => $this->stringValue($mapping->credit_account_reference),
                    'side' => CommercialLedgerEntrySide::Credit->value,
                    'amount_minor' => $amount,
                ],
            ],
        ), $actor, $reason);
    }

    private function storedPosting(mixed $snapshot): CommercialLedgerPostingDefinition
    {
        try {
            $value = json_decode($this->stringValue($snapshot), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.',
                previous: $exception);
        }
        if (! is_array($value) || array_is_list($value) || ! is_array($value['entries'] ?? null)) {
            throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
        }

        return new CommercialLedgerPostingDefinition(
            $this->stringValue($value['context_reference'] ?? null),
            $this->stringValue($value['period_reference'] ?? null),
            $this->stringValue($value['currency_code'] ?? null),
            $this->stringValue($value['source_event_reference'] ?? null),
            $this->stringValue($value['idempotency_key'] ?? null),
            CommercialInstant::parse($this->stringValue($value['event_at'] ?? null)),
            CommercialInstant::parse($this->stringValue($value['effective_at'] ?? null)),
            $value['entries'],
        );
    }

    private function stringValue(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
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

        throw new InvalidArgumentException('Commercial payment allocation ledger posting is unavailable.');
    }
}
