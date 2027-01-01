<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Posts an exact linked journal reversal after the verified full-payment reversal event. */
final readonly class CommercialPaymentReversalLedgerPostingService
{
    public function __construct(private CommercialLedgerStore $ledger) {}

    public function postReversal(
        CanonicalIdentifier $originalJournal,
        CanonicalIdentifier $execution,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $original = DB::table('commercial_ledger_journals')->where('id', $originalJournal->value)
            ->where('journal_kind', 'original')->where('state', 'posted')
            ->first(['context_reference', 'currency_code', 'source_event_reference']);
        if ($original === null) {
            throw new InvalidArgumentException('Commercial payment reversal ledger source is unavailable.');
        }

        $events = DB::table('durable_outbox')->where('owner', 'commercial')
            ->where('event', CommercialEventContracts::PAYMENT_REVERSED)
            ->whereRaw("payload->>'execution_id' = ?", [$execution->value])->get(['payload', 'created_at']);
        $event = $events->count() === 1 ? $events->first() : null;
        if (! $event instanceof \stdClass) {
            throw new InvalidArgumentException('Commercial payment reversal ledger evidence is unavailable.');
        }
        $eventPayload = $this->verifyEventPayload($this->stringValue($event->payload), $execution);
        $context = $this->stringValue($original->context_reference);
        $currency = $this->stringValue($original->currency_code);
        $allocation = DB::table('commercial_payment_allocations as allocations')
            ->join('commercial_invoices as invoices', 'invoices.id', '=', 'allocations.invoice_id')
            ->where('allocations.id', $this->stringValue($original->source_event_reference))
            ->where('allocations.payment_id', $eventPayload['payment_id'])
            ->where('invoices.commercial_account_reference', $context)
            ->where('invoices.currency', $currency)->exists();
        if (! $allocation) {
            throw new InvalidArgumentException('Commercial payment reversal ledger evidence is unavailable.');
        }
        try {
            $eventAt = CarbonImmutable::parse($this->stringValue($event->created_at));
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Commercial payment reversal ledger evidence is unavailable.',
                previous: $exception);
        }

        $periods = DB::table('commercial_ledger_periods')->where('context_reference', $context)
            ->where('starts_at', '<=', CommercialInstant::encode($eventAt))
            ->where('ends_at', '>', CommercialInstant::encode($eventAt))
            ->get(['stable_reference']);
        $period = $periods->count() === 1 ? $periods->first() : null;
        if (! $period instanceof \stdClass) {
            throw new InvalidArgumentException('Commercial payment reversal accounting period is unavailable.');
        }

        $storedEntries = DB::table('commercial_ledger_entries')->where('journal_id', $originalJournal->value)
            ->orderBy('line_reference')->get(['line_reference', 'account_reference', 'side', 'amount_minor']);
        if ($storedEntries->count() < 2) {
            throw new InvalidArgumentException('Commercial payment reversal source entries are unavailable.');
        }
        $entries = [];
        foreach ($storedEntries as $entry) {
            $side = CommercialLedgerEntrySide::tryFrom($this->stringValue($entry->side));
            if ($side === null) {
                throw new InvalidArgumentException('Commercial payment reversal source entries are unavailable.');
            }
            $lineReference = 'reversal.'.substr(hash('sha256', $originalJournal->value.':'
                .$execution->value.':'.$this->stringValue($entry->line_reference)), 0, 64);
            $entries[] = [
                'line_reference' => $lineReference,
                'account_reference' => $this->stringValue($entry->account_reference),
                'side' => $side === CommercialLedgerEntrySide::Debit
                    ? CommercialLedgerEntrySide::Credit->value : CommercialLedgerEntrySide::Debit->value,
                'amount_minor' => $this->integerValue($entry->amount_minor),
            ];
        }

        $posting = new CommercialLedgerPostingDefinition(
            $context,
            $this->stringValue($period->stable_reference),
            $currency,
            $execution->value,
            'payment-reversal-ledger:'.$originalJournal->value.':'.$execution->value,
            $eventAt,
            $eventAt,
            $entries,
        );

        return $this->ledger->postCorrection(new CommercialLedgerCorrectionDefinition(
            $originalJournal,
            $posting,
            'reversal',
        ), $actor, $reason);
    }

    /** @return array{payment_id:string,execution_id:string,execution_kind:string} */
    private function verifyEventPayload(string $payload, CanonicalIdentifier $execution): array
    {
        try {
            $decoded = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial payment reversal ledger evidence is unavailable.',
                previous: $exception);
        }
        if (! is_array($decoded) || array_is_list($decoded) || count($decoded) !== 3
            || ($decoded['execution_id'] ?? null) !== $execution->value
            || ! in_array($decoded['execution_kind'] ?? null, ['refund', 'chargeback'], true)
            || ! is_string($decoded['payment_id'] ?? null)) {
            throw new InvalidArgumentException('Commercial payment reversal ledger evidence is unavailable.');
        }

        return [
            'payment_id' => $decoded['payment_id'],
            'execution_id' => $decoded['execution_id'],
            'execution_kind' => $decoded['execution_kind'],
        ];
    }

    private function stringValue(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Commercial payment reversal ledger source is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $integer = filter_var($value, FILTER_VALIDATE_INT);
            if ($integer !== false && $integer > 0) {
                return $integer;
            }
        }

        throw new InvalidArgumentException('Commercial payment reversal source entries are unavailable.');
    }
}
