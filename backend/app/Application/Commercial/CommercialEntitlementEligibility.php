<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Derived commercial eligibility for one typed entitlement reference.
 *
 * This is not a Permission, Scope, Clearance, Delegation or Approval. It
 * retains the exact typed catalogue value when configured; usage and
 * overrides remain separate governed contracts.
 */
final readonly class CommercialEntitlementEligibility
{
    /** @param list<string> $sources */
    public function __construct(
        public string $entitlementReference,
        public CommercialEntitlementEligibilityState $state,
        public ?CommercialEntitlementDefinition $definition,
        public CanonicalIdentifier $subscription,
        public array $sources,
        public string $reason,
    ) {}

    /**
     * Group 11.06. Compose only independently eligible values keyed by their
     * unique contractual source. The replacement source must already have
     * passed override authorization. Never infer precedence from input order.
     *
     * @param  array<array-key,mixed>  $values
     * @param  list<string>  $controlledStrings
     */
    public function compose(array $values, array $controlledStrings = [],
        ?string $authorizedReplacement = null): int|string|bool|CommercialEntitlementLimit
    {
        if ($this->state !== CommercialEntitlementEligibilityState::Effective) {
            return match ($this->state) {
                CommercialEntitlementEligibilityState::Restricted => CommercialEntitlementLimit::Restricted,
                CommercialEntitlementEligibilityState::NotApplicable => CommercialEntitlementLimit::NotApplicable,
                default => CommercialEntitlementLimit::Missing,
            };
        }
        $definition = $this->definition;
        if ($definition === null || $values === []) {
            return CommercialEntitlementLimit::Missing;
        }
        if ($controlledStrings !== [] && $controlledStrings !== $definition->controlledValues) {
            throw new InvalidArgumentException('Commercial entitlement controlled values are unavailable.');
        }
        $rule = $definition->composition;
        foreach ($values as $source => $value) {
            $valid = match ($definition->valueType) {
                'boolean' => is_bool($value),
                'integer' => (is_int($value) && $value >= 0) || $value === CommercialEntitlementLimit::Unlimited,
                'decimal' => $value === CommercialEntitlementLimit::Unlimited
                    || (is_string($value) && preg_match('/^(0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $value) === 1),
                'string' => is_string($value) && $value !== ''
                    && in_array($value, $definition->controlledValues, true),
                default => false,
            };
            if (! is_string($source) || $source === '' || trim($source) !== $source || ! $valid) {
                throw new InvalidArgumentException('Commercial entitlement contribution is unavailable.');
            }
        }
        if ($rule === CommercialEntitlementComposition::Replacement) {
            if ($authorizedReplacement === null || ! array_key_exists($authorizedReplacement, $values)) {
                throw new InvalidArgumentException('Commercial entitlement replacement is unavailable.');
            }

            return self::scalar($values[$authorizedReplacement]);
        }
        if ($authorizedReplacement !== null) {
            throw new InvalidArgumentException('Commercial entitlement override is unsupported.');
        }
        if ($rule === CommercialEntitlementComposition::Exclusive) {
            if (count($values) !== 1) {
                throw new InvalidArgumentException('Commercial entitlement sources conflict.');
            }

            return self::scalar(reset($values));
        }
        if ($rule === CommercialEntitlementComposition::Boolean && $definition->valueType === 'boolean') {
            return in_array(true, $values, true);
        }
        if (! in_array($rule, [CommercialEntitlementComposition::Maximum, CommercialEntitlementComposition::Additive], true)
            || ! in_array($definition->valueType, ['integer', 'decimal'], true)) {
            throw new InvalidArgumentException('Commercial entitlement composition is unsupported.');
        }
        if (in_array(CommercialEntitlementLimit::Unlimited, $values, true)) {
            return CommercialEntitlementLimit::Unlimited;
        }
        $result = BigDecimal::of(0);
        foreach ($values as $value) {
            if (! is_int($value) && ! is_string($value)) {
                throw new InvalidArgumentException('Commercial entitlement amount is unavailable.');
            }
            $candidate = BigDecimal::of($value);
            if ($rule === CommercialEntitlementComposition::Additive) {
                $result = $result->plus($candidate);
            } elseif ($candidate->isGreaterThan($result)) {
                $result = $candidate;
            }
        }
        if ($definition->valueType === 'decimal') {
            return (string) $result->strippedOfTrailingZeros();
        }
        if ($result->isGreaterThan(PHP_INT_MAX)) {
            throw new InvalidArgumentException('Commercial entitlement exceeds supported precision.');
        }

        return $result->toInt();
    }

    /** Return only this exact published Entitlement version's configured value. */
    public function configuredValue(): int|string|bool|CommercialEntitlementLimit
    {
        if ($this->state !== CommercialEntitlementEligibilityState::Effective) {
            return match ($this->state) {
                CommercialEntitlementEligibilityState::Restricted => CommercialEntitlementLimit::Restricted,
                CommercialEntitlementEligibilityState::NotApplicable => CommercialEntitlementLimit::NotApplicable,
                default => CommercialEntitlementLimit::Missing,
            };
        }

        return $this->definition === null
            ? CommercialEntitlementLimit::Missing
            : ($this->definition->configuredValue ?? CommercialEntitlementLimit::Missing);
    }

    private static function scalar(mixed $value): int|string|bool|CommercialEntitlementLimit
    {
        if (is_int($value) || is_string($value) || is_bool($value) || $value === CommercialEntitlementLimit::Unlimited) {
            return $value;
        }

        throw new InvalidArgumentException('Commercial entitlement value is unavailable.');
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'entitlement_reference' => $this->entitlementReference,
            'state' => $this->state->value,
            'definition' => $this->definition?->toArray(),
            'subscription' => $this->subscription->value,
            'sources' => $this->sources,
            'reason' => $this->reason,
        ];
    }
}
