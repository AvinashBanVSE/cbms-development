<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Derives settlement balances from obligations and authoritative payout states. */
final class CommercialSettlementBalanceReader
{
    public function read(string $contextReference, string $obligationReference): CommercialSettlementBalance
    {
        $this->reference($contextReference, 'Settlement balance context reference');
        $this->reference($obligationReference, 'Settlement balance obligation reference');
        $obligation = DB::table('commercial_settlement_obligations')
            ->where('context_reference', $contextReference)
            ->where('obligation_reference', $obligationReference)
            ->first();
        if ($obligation === null) {
            throw new InvalidArgumentException('Commercial settlement obligation is unavailable.');
        }
        $obligationId = $this->stringValue($obligation->id, 'Settlement obligation identity');
        $amount = $this->integerValue($obligation->amount_minor, 'Settlement obligation amount');
        $currency = $this->stringValue($obligation->currency, 'Settlement obligation currency');
        // One statement gives both buckets the same MVCC snapshot while a
        // payout can move from reserved to settled concurrently.
        $totals = DB::table('commercial_payout_allocations as allocations')
            ->join('commercial_payouts as payouts', 'payouts.id', '=', 'allocations.payout_id')
            ->where('allocations.obligation_id', $obligationId)
            ->selectRaw(
                'COALESCE(SUM(CASE WHEN payouts.state IN (?, ?) THEN allocations.amount_minor ELSE 0 END), 0) AS reserved_minor, '.
                'COALESCE(SUM(CASE WHEN payouts.state = ? THEN allocations.amount_minor ELSE 0 END), 0) AS settled_minor',
                [CommercialPayoutState::Pending->value, CommercialPayoutState::Processing->value,
                    CommercialPayoutState::Successful->value],
            )->first();
        if ($totals === null) {
            throw new InvalidArgumentException('Commercial settlement balance is unavailable.');
        }
        $reserved = $this->integerValue($totals->reserved_minor, 'Settlement reserved amount');
        $settled = $this->integerValue($totals->settled_minor, 'Settlement settled amount');
        if ($reserved > $amount || $settled > $amount || $reserved > $amount - $settled) {
            throw new InvalidArgumentException('Commercial settlement balance is inconsistent.');
        }

        return new CommercialSettlementBalance(
            $contextReference, $obligationReference, $amount, $reserved, $settled,
            $amount - $settled, $currency,
        );
    }

    private function reference(string $value, string $label): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $value) !== 1) {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function integerValue(mixed $value, string $label): int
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

        throw new InvalidArgumentException($label.' is unavailable.');
    }
}
