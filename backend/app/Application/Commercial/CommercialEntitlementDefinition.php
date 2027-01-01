<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/**
 * Typed entitlement metadata and optional approved configured value for this
 * immutable catalogue version. It carries no permission, scope or executable
 * calculation.
 */
final readonly class CommercialEntitlementDefinition
{
    /** @param list<string> $controlledValues */
    public function __construct(
        public string $valueType,
        public string $unit,
        public string $context,
        public CommercialEntitlementComposition $composition,
        public int|string|bool|CommercialEntitlementLimit|null $configuredValue = null,
        public array $controlledValues = [],
    ) {
        if (! in_array($valueType, ['boolean', 'integer', 'decimal', 'string'], true)) {
            throw new InvalidArgumentException('Commercial entitlement value type is unavailable.');
        }
        if ((in_array($composition, [CommercialEntitlementComposition::Additive,
            CommercialEntitlementComposition::Maximum], true)
                && ! in_array($valueType, ['integer', 'decimal'], true))
            || ($composition === CommercialEntitlementComposition::Boolean && $valueType !== 'boolean')) {
            throw new InvalidArgumentException('Commercial entitlement composition is unsupported for its value type.');
        }
        self::identifier($unit, 'Commercial entitlement unit');
        self::identifier($context, 'Commercial entitlement context');
        self::validateControlledValues($valueType, $configuredValue, $controlledValues);
    }

    /** @param array<array-key,mixed> $value */
    public static function fromArray(array $value): self
    {
        $keys = ['value_type', 'unit', 'context', 'composition'];
        if (array_diff(array_keys($value), [...$keys, 'configured_value', 'controlled_values']) !== []
            || array_diff($keys, array_keys($value)) !== []) {
            throw new InvalidArgumentException('Commercial entitlement definition is unavailable.');
        }

        $configuredValue = null;
        if (array_key_exists('configured_value', $value)) {
            $configured = $value['configured_value'];
            if (! is_array($configured) || array_is_list($configured)) {
                throw new InvalidArgumentException('Commercial entitlement configured value is unavailable.');
            }
            if (($configured['state'] ?? null) === 'unlimited' && count($configured) === 1) {
                $configuredValue = CommercialEntitlementLimit::Unlimited;
            } elseif (($configured['state'] ?? null) === 'finite' && count($configured) === 2
                && array_key_exists('value', $configured)) {
                $configuredValue = $configured['value'];
                if (! is_int($configuredValue) && ! is_string($configuredValue) && ! is_bool($configuredValue)) {
                    throw new InvalidArgumentException('Commercial entitlement configured value is unavailable.');
                }
            } else {
                throw new InvalidArgumentException('Commercial entitlement configured value is unavailable.');
            }
        }
        $rawControlledValues = $value['controlled_values'] ?? [];
        if (! is_array($rawControlledValues) || ! array_is_list($rawControlledValues)) {
            throw new InvalidArgumentException('Commercial entitlement controlled values are unavailable.');
        }
        $controlledValues = [];
        foreach ($rawControlledValues as $controlledValue) {
            if (! is_string($controlledValue)) {
                throw new InvalidArgumentException('Commercial entitlement controlled values are unavailable.');
            }
            $controlledValues[] = $controlledValue;
        }

        return new self(
            self::string($value['value_type'] ?? null),
            self::string($value['unit'] ?? null),
            self::string($value['context'] ?? null),
            CommercialEntitlementComposition::tryFrom(self::string($value['composition'] ?? null))
                ?? throw new InvalidArgumentException('Commercial entitlement composition is unavailable.'),
            $configuredValue,
            $controlledValues,
        );
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $value = [
            'value_type' => $this->valueType,
            'unit' => $this->unit,
            'context' => $this->context,
            'composition' => $this->composition->value,
        ];
        if ($this->configuredValue !== null) {
            $value['configured_value'] = $this->configuredValue === CommercialEntitlementLimit::Unlimited
                ? ['state' => 'unlimited']
                : ['state' => 'finite', 'value' => $this->configuredValue];
        }
        if ($this->controlledValues !== []) {
            $value['controlled_values'] = $this->controlledValues;
        }

        return $value;
    }

    private static function string(mixed $value): string
    {
        if (! is_string($value)) {
            throw new InvalidArgumentException('Commercial entitlement definition is unavailable.');
        }

        return $value;
    }

    private static function identifier(string $value, string $label): void
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $value) !== 1) {
            throw new InvalidArgumentException($label.' is unavailable.');
        }
    }

    /** @param array<array-key,mixed> $values */
    private static function validateControlledValues(
        string $type,
        int|string|bool|CommercialEntitlementLimit|null $configured,
        array $values,
    ): void {
        if (! array_is_list($values)) {
            throw new InvalidArgumentException('Commercial entitlement controlled values are unavailable.');
        }
        $normalized = [];
        foreach ($values as $value) {
            if (! is_string($value) || $value === '' || trim($value) !== $value) {
                throw new InvalidArgumentException('Commercial entitlement controlled values are unavailable.');
            }
            $normalized[] = $value;
        }
        if (count($normalized) !== count(array_unique($normalized))) {
            throw new InvalidArgumentException('Commercial entitlement controlled values are unavailable.');
        }
        sort($normalized);
        if ($values !== $normalized) {
            throw new InvalidArgumentException('Commercial entitlement controlled values must be canonical.');
        }
        $valid = match ($type) {
            'boolean' => is_bool($configured),
            'integer' => (is_int($configured) && $configured >= 0)
                || $configured === CommercialEntitlementLimit::Unlimited,
            'decimal' => $configured === CommercialEntitlementLimit::Unlimited
                || (is_string($configured) && preg_match('/^(0|[1-9][0-9]*)(?:\.[0-9]+)?$/D', $configured) === 1),
            'string' => is_string($configured) && in_array($configured, $normalized, true),
            default => false,
        };
        if ($configured !== null && ! $valid) {
            throw new InvalidArgumentException('Commercial entitlement configured value does not match its type.');
        }
        if ($type !== 'string' && $normalized !== []) {
            throw new InvalidArgumentException('Controlled values apply only to String entitlements.');
        }
    }
}
