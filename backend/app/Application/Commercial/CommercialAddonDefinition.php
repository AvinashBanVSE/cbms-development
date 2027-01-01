<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use InvalidArgumentException;

/** Versioned applicability, quantity and entitlement references for a commercial Add-on. */
final readonly class CommercialAddonDefinition
{
    /** @var list<CommercialSubscriptionFamily> */
    public array $eligibleFamilies;

    /** @var list<array{product_reference:string,product_version:int}> */
    public array $compatibleProducts;

    /** @var list<array{entitlement_reference:string,entitlement_version:int}> */
    public array $entitlementBindings;

    /** @var list<array{capacity_reference:string,capacity_version:int}> */
    public array $capacityBindings;

    /** @var list<CommercialAddonCapacityContribution> */
    public array $capacityContributions;

    /** @param array<array-key,mixed> $value */
    public static function fromArray(array $value): self
    {
        $keys = ['addon_type', 'eligible_families', 'compatible_products', 'entitlement_bindings',
            'capacity_bindings', 'independent_service_eligible'];
        $hasCapacityContributions = array_key_exists('capacity_contributions', $value);
        $quantityKeys = ['minimum_quantity', 'maximum_quantity', 'stackable'];
        $hasQuantityPolicy = array_intersect($quantityKeys, array_keys($value)) !== [];
        if (array_diff(array_keys($value), [...$keys, ...$quantityKeys, 'capacity_contributions']) !== []
            || array_diff($keys, array_keys($value)) !== []
            || ($hasQuantityPolicy && array_diff($quantityKeys, array_keys($value)) !== [])) {
            throw new InvalidArgumentException('Commercial add-on definition is unavailable.');
        }
        $minimumQuantity = $hasQuantityPolicy ? ($value['minimum_quantity'] ?? null) : 1;
        $maximumQuantity = $hasQuantityPolicy ? ($value['maximum_quantity'] ?? null) : 1;
        $stackable = $hasQuantityPolicy ? ($value['stackable'] ?? null) : false;
        if (! is_int($minimumQuantity) || $minimumQuantity < 1
            || ! is_int($maximumQuantity) || $maximumQuantity < $minimumQuantity
            || ! is_bool($stackable)) {
            throw new InvalidArgumentException('Commercial add-on quantity policy is unavailable.');
        }
        $type = is_string($value['addon_type'] ?? null)
            ? CommercialAddonType::tryFrom($value['addon_type']) : null;
        $families = $value['eligible_families'] ?? null;
        $products = $value['compatible_products'] ?? null;
        $entitlements = $value['entitlement_bindings'] ?? null;
        $capacities = $value['capacity_bindings'] ?? null;
        $capacityContributions = $value['capacity_contributions'] ?? [];
        $independentServiceEligible = $value['independent_service_eligible'] ?? null;
        if ($type === null || ! is_array($families) || ! array_is_list($families)
            || ! is_array($products) || ! array_is_list($products)
            || ! is_array($entitlements) || ! array_is_list($entitlements)
            || ! is_array($capacities) || ! array_is_list($capacities)
            || ! is_array($capacityContributions) || ! array_is_list($capacityContributions)
            || ! is_bool($independentServiceEligible)
            || ($independentServiceEligible && $type !== CommercialAddonType::Service)) {
            throw new InvalidArgumentException('Commercial add-on definition is unavailable.');
        }
        $independentOnly = $independentServiceEligible && $families === [] && $products === [];
        if (($families === [] || $products === []) && ! $independentOnly) {
            throw new InvalidArgumentException('Commercial add-on applicability is unavailable.');
        }

        $eligibleFamilies = [];
        foreach ($families as $family) {
            $parsed = is_string($family) ? CommercialSubscriptionFamily::tryFrom($family) : null;
            if ($parsed === null || in_array($parsed, $eligibleFamilies, true)) {
                throw new InvalidArgumentException('Commercial add-on family applicability is unavailable.');
            }
            $eligibleFamilies[] = $parsed;
        }

        $compatibleProducts = [];
        foreach ($products as $product) {
            if (! is_array($product) || array_is_list($product)
                || array_diff(array_keys($product), ['product_reference', 'product_version']) !== []
                || array_diff(['product_reference', 'product_version'], array_keys($product)) !== []
                || ! is_string($product['product_reference'] ?? null)
                || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $product['product_reference']) !== 1
                || ! is_int($product['product_version'] ?? null) || $product['product_version'] < 1) {
                throw new InvalidArgumentException('Commercial add-on Product compatibility is unavailable.');
            }
            $binding = ['product_reference' => $product['product_reference'],
                'product_version' => $product['product_version']];
            if (in_array($binding, $compatibleProducts, true)) {
                throw new InvalidArgumentException('Commercial add-on Product compatibility is unavailable.');
            }
            $compatibleProducts[] = $binding;
        }

        $entitlementBindings = [];
        foreach ($entitlements as $entitlement) {
            if (! is_array($entitlement) || array_is_list($entitlement)
                || array_diff(array_keys($entitlement), ['entitlement_reference', 'entitlement_version']) !== []
                || array_diff(['entitlement_reference', 'entitlement_version'], array_keys($entitlement)) !== []
                || ! is_string($entitlement['entitlement_reference'] ?? null)
                || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $entitlement['entitlement_reference']) !== 1
                || ! is_int($entitlement['entitlement_version'] ?? null) || $entitlement['entitlement_version'] < 1) {
                throw new InvalidArgumentException('Commercial add-on entitlement references are unavailable.');
            }
            $binding = ['entitlement_reference' => $entitlement['entitlement_reference'],
                'entitlement_version' => $entitlement['entitlement_version']];
            if (in_array($binding['entitlement_reference'], array_column($entitlementBindings,
                'entitlement_reference'), true)) {
                throw new InvalidArgumentException('Commercial add-on entitlement references are unavailable.');
            }
            $entitlementBindings[] = $binding;
        }
        usort($entitlementBindings, static fn (array $left, array $right): int => [$left['entitlement_reference'], $left['entitlement_version']]
                <=> [$right['entitlement_reference'], $right['entitlement_version']]);
        $capacityBindings = [];
        foreach ($capacities as $capacity) {
            if (! is_array($capacity) || array_is_list($capacity)
                || array_diff(array_keys($capacity), ['capacity_reference', 'capacity_version']) !== []
                || array_diff(['capacity_reference', 'capacity_version'], array_keys($capacity)) !== []
                || ! is_string($capacity['capacity_reference'] ?? null)
                || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $capacity['capacity_reference']) !== 1
                || ! is_int($capacity['capacity_version'] ?? null) || $capacity['capacity_version'] < 1) {
                throw new InvalidArgumentException('Commercial add-on Capacity binding is unavailable.');
            }
            $binding = ['capacity_reference' => $capacity['capacity_reference'],
                'capacity_version' => $capacity['capacity_version']];
            if (in_array($binding['capacity_reference'], array_column($capacityBindings,
                'capacity_reference'), true)) {
                throw new InvalidArgumentException('Commercial add-on Capacity binding is unavailable.');
            }
            $capacityBindings[] = $binding;
        }
        usort($capacityBindings, static fn (array $left, array $right): int => [$left['capacity_reference'], $left['capacity_version']]
                <=> [$right['capacity_reference'], $right['capacity_version']]);
        $parsedContributions = [];
        foreach ($capacityContributions as $contribution) {
            if (! is_array($contribution)) {
                throw new InvalidArgumentException('Commercial Add-on capacity contribution is unavailable.');
            }
            $parsed = CommercialAddonCapacityContribution::fromArray($contribution);
            if (! in_array(['capacity_reference' => $parsed->capacityReference,
                'capacity_version' => $parsed->capacityVersion], $capacityBindings, true)
                || in_array($parsed->capacityReference, array_map(
                    static fn (CommercialAddonCapacityContribution $item): string => $item->capacityReference,
                    $parsedContributions), true)) {
                throw new InvalidArgumentException('Commercial Add-on capacity contribution binding is unavailable.');
            }
            if ($parsed->perUnitContribution > intdiv(PHP_INT_MAX, $maximumQuantity)) {
                throw new InvalidArgumentException('Commercial Add-on capacity contribution exceeds its quantity range.');
            }
            $parsedContributions[] = $parsed;
        }
        if ($hasCapacityContributions && count($parsedContributions) !== count($capacityBindings)) {
            throw new InvalidArgumentException('Commercial Add-on capacity contributions are incomplete.');
        }
        usort($parsedContributions, static fn (CommercialAddonCapacityContribution $left,
            CommercialAddonCapacityContribution $right): int => [$left->capacityReference, $left->capacityVersion]
                <=> [$right->capacityReference, $right->capacityVersion]);
        if (! $independentOnly && $entitlementBindings === [] && $capacityBindings === []) {
            throw new InvalidArgumentException('Commercial add-on composition references are unavailable.');
        }
        usort($compatibleProducts, static fn (array $left, array $right): int => [$left['product_reference'], $left['product_version']] <=> [$right['product_reference'], $right['product_version']]);

        return new self($type, $eligibleFamilies, $compatibleProducts, $entitlementBindings, $capacityBindings,
            $parsedContributions,
            $independentServiceEligible, $minimumQuantity, $maximumQuantity, $stackable);
    }

    /** @param list<CommercialSubscriptionFamily> $eligibleFamilies
     * @param  list<array{product_reference:string,product_version:int}>  $compatibleProducts
     * @param  list<array{entitlement_reference:string,entitlement_version:int}>  $entitlementBindings
     * @param  list<array{capacity_reference:string,capacity_version:int}>  $capacityBindings
     * @param  list<CommercialAddonCapacityContribution>  $capacityContributions
     */
    private function __construct(
        public CommercialAddonType $type,
        array $eligibleFamilies,
        array $compatibleProducts,
        array $entitlementBindings,
        array $capacityBindings,
        array $capacityContributions,
        public bool $independentServiceEligible,
        public int $minimumQuantity,
        public int $maximumQuantity,
        public bool $stackable,
    ) {
        if ($independentServiceEligible && $type !== CommercialAddonType::Service) {
            throw new InvalidArgumentException('Commercial add-on independent service eligibility is unavailable.');
        }
        if ($minimumQuantity < 1 || $maximumQuantity < $minimumQuantity) {
            throw new InvalidArgumentException('Commercial add-on quantity policy is unavailable.');
        }
        $independentOnly = $independentServiceEligible && $eligibleFamilies === [] && $compatibleProducts === [];
        if (($eligibleFamilies === [] || $compatibleProducts === []) && ! $independentOnly) {
            throw new InvalidArgumentException('Commercial add-on applicability is unavailable.');
        }
        if (! $independentOnly && $entitlementBindings === [] && $capacityBindings === []) {
            throw new InvalidArgumentException('Commercial add-on composition references are unavailable.');
        }
        $this->eligibleFamilies = $eligibleFamilies;
        $this->compatibleProducts = $compatibleProducts;
        $this->entitlementBindings = $entitlementBindings;
        $this->capacityBindings = $capacityBindings;
        $this->capacityContributions = $capacityContributions;
    }

    public function providesEntitlement(string $reference, int $version): bool
    {
        foreach ($this->entitlementBindings as $binding) {
            if ($binding['entitlement_reference'] === $reference && $binding['entitlement_version'] === $version) {
                return true;
            }
        }

        return false;
    }

    public function entitlementVersion(string $reference): ?int
    {
        foreach ($this->entitlementBindings as $binding) {
            if ($binding['entitlement_reference'] === $reference) {
                return $binding['entitlement_version'];
            }
        }

        return null;
    }

    public function includesCapacity(string $reference, int $version): bool
    {
        foreach ($this->capacityBindings as $binding) {
            if ($binding['capacity_reference'] === $reference && $binding['capacity_version'] === $version) {
                return true;
            }
        }

        return false;
    }

    public function contributionForCapacity(string $reference, int $version): ?CommercialAddonCapacityContribution
    {
        foreach ($this->capacityContributions as $contribution) {
            if ($contribution->capacityReference === $reference && $contribution->capacityVersion === $version) {
                return $contribution;
            }
        }

        return null;
    }

    public function permitsQuantity(int $quantity): bool
    {
        return $quantity >= $this->minimumQuantity && $quantity <= $this->maximumQuantity;
    }

    public function appliesTo(
        CommercialSubscriptionFamily $family,
        string $productReference,
        int $productVersion,
    ): bool {
        if (! in_array($family, $this->eligibleFamilies, true)) {
            return false;
        }

        foreach ($this->compatibleProducts as $product) {
            if ($product['product_reference'] === $productReference && $product['product_version'] === $productVersion) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'addon_type' => $this->type->value,
            'eligible_families' => array_map(static fn (CommercialSubscriptionFamily $family): string => $family->value,
                $this->eligibleFamilies),
            'compatible_products' => $this->compatibleProducts,
            'entitlement_bindings' => $this->entitlementBindings,
            'capacity_bindings' => $this->capacityBindings,
            ...($this->capacityContributions === [] ? [] : [
                'capacity_contributions' => array_map(
                    static fn (CommercialAddonCapacityContribution $contribution): array => $contribution->toArray(),
                    $this->capacityContributions),
            ]),
            'independent_service_eligible' => $this->independentServiceEligible,
            'minimum_quantity' => $this->minimumQuantity,
            'maximum_quantity' => $this->maximumQuantity,
            'stackable' => $this->stackable,
        ];
    }
}
