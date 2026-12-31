<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Group 11.10. Both initiators hold the same payment row lock until commit. */
final class CommercialPaymentReservations
{
    public static function reservedAmount(CanonicalIdentifier $payment): int
    {
        $states = [CommercialChargebackExecutionState::Pending->value,
            CommercialChargebackExecutionState::Processing->value, CommercialChargebackExecutionState::Successful->value];
        $chargebacks = self::total(DB::table('commercial_chargeback_executions')
            ->where('payment_attempt_id', $payment->value)->whereIn('state', $states)->sum('amount_minor'));
        $refunds = self::total(DB::table('commercial_refund_executions')
            ->where('payment_attempt_id', $payment->value)
            ->whereIn('state', [CommercialRefundExecutionState::Pending->value,
                CommercialRefundExecutionState::Processing->value, CommercialRefundExecutionState::Successful->value])
            ->sum('amount_minor'));
        if ($chargebacks > PHP_INT_MAX - $refunds) {
            throw new InvalidArgumentException('Commercial payment balance exceeds supported precision.');
        }

        return $chargebacks + $refunds;
    }

    /** @return array{amount_minor:int,sources:list<array{type:string,reference:string,amount_minor:int}>} */
    public static function confirmedReversals(CanonicalIdentifier $payment): array
    {
        $sources = [];
        foreach (DB::table('commercial_chargeback_executions')
            ->where('payment_attempt_id', $payment->value)
            ->where('state', CommercialChargebackExecutionState::Successful->value)
            ->orderBy('id')->get(['id', 'amount_minor']) as $row) {
            $sources[] = [
                'type' => 'chargeback',
                'reference' => self::identifier($row->id),
                'amount_minor' => self::total($row->amount_minor),
            ];
        }
        foreach (DB::table('commercial_refund_executions')
            ->where('payment_attempt_id', $payment->value)
            ->where('state', CommercialRefundExecutionState::Successful->value)
            ->orderBy('id')->get(['id', 'amount_minor']) as $row) {
            $sources[] = [
                'type' => 'refund',
                'reference' => self::identifier($row->id),
                'amount_minor' => self::total($row->amount_minor),
            ];
        }
        usort($sources, static fn (array $left, array $right): int => [$left['type'], $left['reference']]
            <=> [$right['type'], $right['reference']]);
        $total = 0;
        foreach ($sources as $source) {
            if ($total > PHP_INT_MAX - $source['amount_minor']) {
                throw new InvalidArgumentException('Commercial payment balance exceeds supported precision.');
            }
            $total += $source['amount_minor'];
        }

        return ['amount_minor' => $total, 'sources' => $sources];
    }

    private static function total(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! ctype_digit((string) $value)
            || (string) (int) $value !== (string) $value) {
            throw new InvalidArgumentException('Commercial payment total is unavailable.');
        }

        return (int) $value;
    }

    private static function identifier(mixed $value): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Commercial payment reversal identity is unavailable.');
        }

        return $value;
    }
}
