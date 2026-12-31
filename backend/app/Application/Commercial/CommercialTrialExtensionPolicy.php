<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Explicit accepted bounds for Trial extension; no platform default is inferred. */
final readonly class CommercialTrialExtensionPolicy
{
    public function __construct(
        public int $maximumCount,
        public int $maximumSecondsPerExtension,
    ) {
        if ($maximumCount < 1 || $maximumSecondsPerExtension < 1) {
            throw new InvalidArgumentException('Trial extension policy is unavailable.');
        }
    }

    /** @param array<string,mixed> $terms */
    public static function fromAcceptedTerms(array $terms): ?self
    {
        $policy = $terms['trial_extension_policy'] ?? null;
        if (! is_array($policy) || array_is_list($policy)
            || array_diff(array_keys($policy), ['maximum_count', 'maximum_seconds_per_extension']) !== []
            || count($policy) !== 2 || ! is_int($policy['maximum_count'] ?? null)
            || ! is_int($policy['maximum_seconds_per_extension'] ?? null)
            || $policy['maximum_count'] < 1 || $policy['maximum_seconds_per_extension'] < 1) {
            return null;
        }

        return new self($policy['maximum_count'], $policy['maximum_seconds_per_extension']);
    }
}
