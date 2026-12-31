<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Illuminate\Support\Facades\DB;

/** Matches a duplicate provider callback to one immutable, already committed instruction outcome. */
final readonly class CommercialExecutionOutcomeReplayGuard
{
    public function matches(
        object $row,
        string $historyTable,
        string $historyIdentityColumn,
        string $snapshotIdentityKey,
        int $expectedRevision,
        string $outcome,
        string $providerReference,
        int $amountMinor,
        string $currency,
        string $evidenceReference,
    ): bool {
        if ($expectedRevision < 1 || $expectedRevision === PHP_INT_MAX) {
            return false;
        }
        $revision = $this->integerValue($this->rowValue($row, 'revision'));
        if ($revision !== $expectedRevision + 1
            || $this->rowValue($row, 'state') !== $outcome
            || $this->rowValue($row, 'outcome_provider_reference') !== $providerReference
            || $this->rowValue($row, 'outcome_evidence_reference') !== $evidenceReference
            || $this->integerValue($this->rowValue($row, 'amount_minor')) !== $amountMinor
            || $this->rowValue($row, 'currency') !== $currency) {
            return false;
        }

        $identity = $this->rowValue($row, 'id');
        if (! is_string($identity) || $identity === '') {
            return false;
        }
        $history = DB::table($historyTable)->where($historyIdentityColumn, $identity)
            ->where('revision', $revision)->where('state', $outcome)->first(['snapshot']);
        if ($history === null || ! is_string($history->snapshot)) {
            return false;
        }
        try {
            $snapshot = json_decode($history->snapshot, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (! is_array($snapshot)) {
            return false;
        }

        return ($snapshot[$snapshotIdentityKey] ?? null) === $identity
            && ($snapshot['provider_reference'] ?? null) === $providerReference
            && ($snapshot['evidence_reference'] ?? null) === $evidenceReference
            && ($snapshot['outcome'] ?? null) === $outcome
            && ($snapshot['revision'] ?? null) === $revision;
    }

    private function rowValue(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value)) {
            $validated = filter_var($value, FILTER_VALIDATE_INT);
            if ($validated !== false) {
                return $validated;
            }
        }

        return 0;
    }
}
