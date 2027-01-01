<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Applies only the published typed capacity composition rules. */
final class CommercialCapacityComposition
{
    /**
     * @param  list<array{composition:CommercialEntitlementComposition,per_unit:int,quantity:int}>  $contributions
     */
    public static function effectiveLimit(?int $base, array $contributions): ?int
    {
        if ($base !== null && $base < 0) {
            throw new InvalidArgumentException('Commercial capacity limit is unavailable.');
        }
        if (! array_is_list($contributions)) {
            throw new InvalidArgumentException('Commercial capacity composition is unavailable.');
        }
        foreach ($contributions as $contribution) {
            if (! is_array($contribution) || array_is_list($contribution)
                || array_diff(array_keys($contribution), ['composition', 'per_unit', 'quantity']) !== []
                || array_diff(['composition', 'per_unit', 'quantity'], array_keys($contribution)) !== []
                || ! ($contribution['composition'] ?? null) instanceof CommercialEntitlementComposition
                || ! is_int($contribution['per_unit'] ?? null)
                || ! is_int($contribution['quantity'] ?? null)) {
                throw new InvalidArgumentException('Commercial capacity composition is unavailable.');
            }
        }
        if ($contributions === []) {
            return $base;
        }
        $composition = $contributions[0]['composition'];
        $values = [];
        foreach ($contributions as $contribution) {
            if ($contribution['composition'] !== $composition || $contribution['per_unit'] < 0
                || $contribution['quantity'] < 1
                || $contribution['per_unit'] > intdiv(PHP_INT_MAX, $contribution['quantity'])) {
                throw new InvalidArgumentException('Commercial capacity composition is unavailable.');
            }
            $values[] = $contribution['per_unit'] * $contribution['quantity'];
        }
        $addons = match ($composition) {
            CommercialEntitlementComposition::Additive => self::sum($values),
            CommercialEntitlementComposition::Maximum => max($values),
            // Exclusive permits one compatible Add-on source alongside its base capacity.
            CommercialEntitlementComposition::Exclusive => count($values) === 1
                ? $values[0] : throw new InvalidArgumentException('Exclusive capacity Add-ons conflict.'),
            // Replacement is an explicit typed rule: one accepted replacement supersedes the base.
            CommercialEntitlementComposition::Replacement => count($values) === 1
                ? $values[0] : throw new InvalidArgumentException('Replacement capacity Add-ons conflict.'),
            default => throw new InvalidArgumentException('Commercial capacity composition is unsupported.'),
        };
        if ($composition === CommercialEntitlementComposition::Replacement) {
            return $addons;
        }
        if ($base === null) {
            return null;
        }
        if ($composition === CommercialEntitlementComposition::Additive) {
            if ($base > PHP_INT_MAX - $addons) {
                throw new InvalidArgumentException('Commercial capacity composition exceeds its supported range.');
            }

            return $base + $addons;
        }

        return max($base, $addons);
    }

    /** @param list<int> $values */
    private static function sum(array $values): int
    {
        $total = 0;
        foreach ($values as $value) {
            if ($total > PHP_INT_MAX - $value) {
                throw new InvalidArgumentException('Commercial capacity composition exceeds its supported range.');
            }
            $total += $value;
        }

        return $total;
    }
}
