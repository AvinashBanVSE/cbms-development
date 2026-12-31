<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Reads explicit accepted-term entitlement subsets without supplying defaults. */
final class CommercialSubscriptionEntitlementPolicy
{
    /** @param array<array-key,mixed> $terms
     * @return list<string>|null
     */
    public static function references(array $terms, string $key): ?array
    {
        foreach (array_keys($terms) as $termKey) {
            if (! is_string($termKey)) {
                return null;
            }
        }
        if (! array_key_exists($key, $terms) || ! is_array($terms[$key]) || ! array_is_list($terms[$key])) {
            return null;
        }
        $references = [];
        $seen = [];
        foreach ($terms[$key] as $reference) {
            if (! is_string($reference) || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $reference) !== 1) {
                return null;
            }
            if (isset($seen[$reference])) {
                return null;
            }
            $seen[$reference] = true;
            $references[] = $reference;
        }

        return $references;
    }

    /** @param array<array-key,mixed> $terms
     * @return list<string>
     */
    public static function requireReferences(array $terms, string $key): array
    {
        return self::references($terms, $key)
            ?? throw new InvalidArgumentException('Accepted subscription entitlement policy is unavailable.');
    }
}
