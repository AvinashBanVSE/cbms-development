<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Brick\Math\BigInteger;
use DateTimeImmutable;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Validates the persisted posted-journal set before an authorized period close. */
final readonly class DatabaseCommercialLedgerPeriodGovernanceEvidenceVerifier implements CommercialLedgerPeriodGovernanceEvidenceVerifier
{
    public function verify(CommercialLedgerPeriodGovernanceBinding $binding): string
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Commercial financial period governance requires a transaction.');
        }
        if ($binding->operation === 'reopen') {
            return $this->verifyReopeningApproval($binding);
        }
        if ($binding->operation !== 'close') {
            throw new InvalidArgumentException('Commercial financial period governance operation is unavailable.');
        }

        $period = DB::table('commercial_ledger_periods')->where('id', $binding->period->value)
            ->where('context_reference', $binding->contextReference)
            ->where('stable_reference', $binding->periodReference)->where('state', 'open')
            ->sharedLock()->first(['starts_at', 'ends_at']);
        if ($period === null || $this->date($period->starts_at)->format('U.u') !== $binding->startsAt->format('U.u')
            || $this->date($period->ends_at)->format('U.u') !== $binding->endsAt->format('U.u')) {
            throw new InvalidArgumentException('Commercial financial period validation binding is stale.');
        }

        $validated = [];
        foreach (DB::table('commercial_ledger_journals')->where('context_reference', $binding->contextReference)
            ->where('period_reference', $binding->periodReference)->where('state', 'posted')->orderBy('id')
            ->get(['id', 'source_event_reference', 'idempotency_key', 'journal_kind', 'linked_journal_id', 'snapshot']) as $journal) {
            $id = $this->string($journal->id, 'Commercial journal identity');
            $snapshot = $this->map($journal->snapshot);
            $kind = $this->string($journal->journal_kind ?? 'original', 'Commercial journal kind');
            if (! in_array($kind, ['original', 'reversal', 'adjustment'], true)) {
                throw new InvalidArgumentException('Commercial journal kind is unavailable.');
            }
            $terms = $kind === 'original' ? $snapshot : $this->map($snapshot['posting'] ?? null);
            if (($terms['context_reference'] ?? null) !== $binding->contextReference
                || ($terms['period_reference'] ?? null) !== $binding->periodReference
                || ($terms['source_event_reference'] ?? null) !== $this->string($journal->source_event_reference,
                    'Commercial source event reference')
                || ($terms['idempotency_key'] ?? null) !== $this->string($journal->idempotency_key,
                    'Commercial journal idempotency key')
                || ($kind === 'original' && $journal->linked_journal_id !== null)
                || ($kind !== 'original'
                    && (($snapshot['journal_kind'] ?? null) !== $kind
                        || ($snapshot['linked_journal_id'] ?? null) !== $journal->linked_journal_id
                        || $journal->linked_journal_id === null))) {
                throw new InvalidArgumentException('Commercial posted journal snapshot is inconsistent.');
            }
            $effectiveAt = $this->date($terms['effective_at'] ?? null);
            if ($effectiveAt < $binding->startsAt || $effectiveAt >= $binding->endsAt) {
                throw new InvalidArgumentException('Commercial posted journal is outside its financial period.');
            }
            $currency = $this->string($terms['currency_code'] ?? null, 'Commercial journal currency');
            $snapshotEntries = $this->entries($terms['entries'] ?? null);
            $persistedEntries = $this->persistedEntries($id, $binding->contextReference, $currency);
            if ($snapshotEntries !== $persistedEntries) {
                throw new InvalidArgumentException('Commercial posted journal entries are inconsistent.');
            }
            $debits = BigInteger::zero();
            $credits = BigInteger::zero();
            foreach ($persistedEntries as $entry) {
                if ($entry['side'] === CommercialLedgerEntrySide::Debit->value) {
                    $debits = $debits->plus($entry['amount_minor']);
                } else {
                    $credits = $credits->plus($entry['amount_minor']);
                }
            }
            if (! $debits->isEqualTo($credits)) {
                throw new InvalidArgumentException('Commercial posted journal is not balanced.');
            }

            $validated[] = [
                'journal_id' => $id,
                'journal_kind' => $kind,
                'linked_journal_id' => $journal->linked_journal_id,
                'snapshot' => $snapshot,
                'entries' => $persistedEntries,
            ];
        }

        try {
            $evidence = json_encode([
                'binding' => $binding->toArray(),
                'journals' => $validated,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Commercial financial period validation evidence is unavailable.',
                previous: $exception);
        }

        return 'financial-validation:sha256:'.hash('sha256', $evidence);
    }

    private function verifyReopeningApproval(CommercialLedgerPeriodGovernanceBinding $binding): string
    {
        $requestId = $binding->approvalRequest?->value;
        if ($requestId === null) {
            throw new InvalidArgumentException('Commercial financial period reopening approval is unavailable.');
        }
        $period = DB::table('commercial_ledger_periods')->where('id', $binding->period->value)
            ->where('context_reference', $binding->contextReference)
            ->where('stable_reference', $binding->periodReference)->where('state', 'closed')
            ->sharedLock()->first(['starts_at', 'ends_at']);
        if ($period === null || $this->date($period->starts_at)->format('U.u') !== $binding->startsAt->format('U.u')
            || $this->date($period->ends_at)->format('U.u') !== $binding->endsAt->format('U.u')) {
            throw new InvalidArgumentException('Commercial financial period reopening approval is unavailable.');
        }
        $request = DB::table('approval_requests')->where('id', $requestId)
            ->where('operation', 'commercial_ledger_periods.reopen')
            ->where('target_reference', $binding->period->value)
            ->where('business_context', $binding->contextReference)
            ->where('requester_reference', $binding->actor->value)
            ->where('state', 'approved')->where('execution_control', 'ready')
            ->whereRaw('valid_from <= clock_timestamp()')
            ->whereRaw('valid_until > clock_timestamp()')
            ->whereNotNull('approved_at')
            ->sharedLock()->first(['id', 'request_key', 'frozen_contract', 'frozen_payload', 'payload_hash',
                'request_fingerprint']);
        if ($request === null) {
            throw new InvalidArgumentException('Commercial financial period reopening approval is unavailable.');
        }
        $payload = $this->map($request->frozen_payload);
        $contract = $this->map($request->frozen_contract);
        $requestKey = $this->string($request->request_key, 'Commercial approval request key');
        $payloadHash = $this->string($request->payload_hash, 'Commercial approval payload fingerprint');
        $fingerprint = $this->string($request->request_fingerprint, 'Commercial approval fingerprint');
        if (preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1
            || ($contract['identity'] ?? null) !== 'commercial_ledger_periods.reopen'
            || ($contract['target'] ?? null) !== $binding->period->value
            || ($contract['business_context'] ?? null) !== $binding->contextReference
            || ($contract['governing_entity'] ?? null) !== $binding->contextReference
            || ($contract['request_key'] ?? null) !== $requestKey
            || ($contract['payload_hash'] ?? null) !== $payloadHash
            || ($contract['request_fingerprint'] ?? null) !== $fingerprint
            || ! hash_equals($payloadHash, hash('sha256', json_encode($binding->toArray(), JSON_THROW_ON_ERROR)))
            || $this->canonical($payload) !== $this->canonical($binding->toArray())) {
            throw new InvalidArgumentException('Commercial financial period reopening approval is unavailable.');
        }

        return 'approval-request:'.$requestId.':sha256:'.$fingerprint;
    }

    /** @return list<array{line_reference:string,account_reference:string,side:string,amount_minor:int}> */
    private function persistedEntries(string $journal, string $context, string $currency): array
    {
        $entries = [];
        $storedCount = DB::table('commercial_ledger_entries')->where('journal_id', $journal)->count();
        foreach (DB::table('commercial_ledger_entries as entries')
            ->join('commercial_ledger_accounts as accounts', function (JoinClause $join) use ($context): void {
                $join->on('accounts.stable_reference', '=', 'entries.account_reference')
                    ->where('accounts.context_reference', '=', $context);
            })->where('entries.journal_id', $journal)->orderBy('entries.line_reference')
            ->get(['entries.line_reference', 'entries.account_reference', 'entries.side', 'entries.amount_minor',
                'accounts.currency_code']) as $entry) {
            if ($this->string($entry->currency_code, 'Commercial ledger account currency') !== $currency) {
                throw new InvalidArgumentException('Commercial posted journal account currency is inconsistent.');
            }
            $entries[] = [
                'line_reference' => $this->string($entry->line_reference, 'Commercial ledger line reference'),
                'account_reference' => $this->string($entry->account_reference,
                    'Commercial ledger account reference'),
                'side' => $this->side($entry->side),
                'amount_minor' => $this->positiveInteger($entry->amount_minor),
            ];
        }
        if ($storedCount !== count($entries) || count($entries) < 2) {
            throw new InvalidArgumentException('Commercial posted journal entries are unavailable.');
        }

        return $entries;
    }

    /** @return list<array{line_reference:string,account_reference:string,side:string,amount_minor:int}> */
    private function entries(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) < 2) {
            throw new InvalidArgumentException('Commercial posted journal snapshot entries are unavailable.');
        }
        $entries = [];
        foreach ($value as $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                throw new InvalidArgumentException('Commercial posted journal snapshot entries are unavailable.');
            }
            $entries[] = [
                'line_reference' => $this->string($entry['line_reference'] ?? null,
                    'Commercial ledger line reference'),
                'account_reference' => $this->string($entry['account_reference'] ?? null,
                    'Commercial ledger account reference'),
                'side' => $this->side($entry['side'] ?? null),
                'amount_minor' => $this->positiveInteger($entry['amount_minor'] ?? null),
            ];
        }
        usort($entries, static fn (array $left, array $right): int => $left['line_reference'] <=> $right['line_reference']);

        return $entries;
    }

    /** @return array<string,mixed> */
    private function map(mixed $value): array
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new InvalidArgumentException('Commercial financial period snapshot is unavailable.',
                    previous: $exception);
            }
        }
        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('Commercial financial period snapshot is unavailable.');
        }
        $result = [];
        foreach (array_keys($value) as $key) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Commercial financial period snapshot is unavailable.');
            }
            $result[$key] = $value[$key];
        }

        return $result;
    }

    /** @param array<string,mixed> $value */
    private function canonical(array $value): string
    {
        $normalize = static function (mixed $item) use (&$normalize): mixed {
            if (! is_array($item)) {
                return $item;
            }
            if (array_is_list($item)) {
                return array_map($normalize, $item);
            }
            ksort($item);
            foreach ($item as &$child) {
                $child = $normalize($child);
            }
            unset($child);

            return $item;
        };

        return json_encode($normalize($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function date(mixed $value): DateTimeImmutable
    {
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException('Commercial financial period timestamp is unavailable.');
        }
        try {
            return new DateTimeImmutable($value);
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Commercial financial period timestamp is unavailable.',
                previous: $exception);
        }
    }

    private function positiveInteger(mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value)) {
            $validated = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($validated !== false) {
                return $validated;
            }
        }

        throw new InvalidArgumentException('Commercial ledger amount is unavailable.');
    }

    private function side(mixed $value): string
    {
        if (! is_string($value) || CommercialLedgerEntrySide::tryFrom($value) === null) {
            throw new InvalidArgumentException('Commercial ledger entry side is unavailable.');
        }

        return $value;
    }

    private function string(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }
}
