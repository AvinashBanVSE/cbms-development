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

    private static function total(mixed $value): int
    {
        if ((! is_int($value) && ! is_string($value)) || ! ctype_digit((string) $value)
            || (string) (int) $value !== (string) $value) {
            throw new InvalidArgumentException('Commercial payment total is unavailable.');
        }

        return (int) $value;
    }
}
