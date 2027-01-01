<?php

declare(strict_types=1);

namespace Tests\Feature\Commercial;

use App\Application\Commercial\CommercialAddonDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class CommercialAddonDefinitionTest extends TestCase
{
    public function test_applicability_is_bound_to_declared_family_and_exact_product_version(): void
    {
        $definition = CommercialAddonDefinition::fromArray([
            'addon_type' => 'feature',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 4]],
            'entitlement_bindings' => [['entitlement_reference' => 'feature.audit', 'entitlement_version' => 2]],
            'capacity_bindings' => [],
            'independent_service_eligible' => false,
        ]);

        self::assertTrue($definition->appliesTo(CommercialSubscriptionFamily::Customer, 'customer.plan', 4));
        self::assertFalse($definition->appliesTo(CommercialSubscriptionFamily::Customer, 'customer.plan', 3));
        self::assertFalse($definition->appliesTo(CommercialSubscriptionFamily::ServiceProvider, 'customer.plan', 4));
        self::assertTrue($definition->providesEntitlement('feature.audit', 2));
        self::assertFalse($definition->providesEntitlement('feature.audit', 1));
        self::assertSame([['entitlement_reference' => 'feature.audit', 'entitlement_version' => 2]],
            $definition->entitlementBindings);
    }

    public function test_incomplete_or_duplicate_applicability_contract_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        CommercialAddonDefinition::fromArray([
            'addon_type' => 'feature',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 4]],
            'entitlement_bindings' => [
                ['entitlement_reference' => 'feature.audit', 'entitlement_version' => 1],
                ['entitlement_reference' => 'feature.audit', 'entitlement_version' => 2],
            ],
            'capacity_bindings' => [],
            'independent_service_eligible' => false,
        ]);
    }

    public function test_only_an_explicit_service_addon_can_omit_a_base_product_binding(): void
    {
        $definition = CommercialAddonDefinition::fromArray([
            'addon_type' => 'service',
            'eligible_families' => [],
            'compatible_products' => [],
            'entitlement_bindings' => [],
            'capacity_bindings' => [],
            'independent_service_eligible' => true,
        ]);

        self::assertTrue($definition->independentServiceEligible);
        self::assertFalse($definition->appliesTo(CommercialSubscriptionFamily::Customer, 'customer.plan', 1));
    }

    public function test_capacity_addon_pins_exact_capacity_catalogue_version(): void
    {
        $definition = CommercialAddonDefinition::fromArray([
            'addon_type' => 'capacity',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 1]],
            'entitlement_bindings' => [],
            'capacity_bindings' => [['capacity_reference' => 'capacity.users', 'capacity_version' => 3]],
            'independent_service_eligible' => false,
        ]);

        self::assertTrue($definition->includesCapacity('capacity.users', 3));
        self::assertFalse($definition->includesCapacity('capacity.users', 2));
    }

    public function test_capacity_addon_version_binds_a_per_unit_contribution_to_exact_capacity_and_unit(): void
    {
        $definition = CommercialAddonDefinition::fromArray([
            'addon_type' => 'capacity',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 1]],
            'entitlement_bindings' => [],
            'capacity_bindings' => [['capacity_reference' => 'capacity.users', 'capacity_version' => 3]],
            'capacity_contributions' => [[
                'capacity_reference' => 'capacity.users', 'capacity_version' => 3,
                'measurement_unit' => 'user', 'composition' => 'additive', 'per_unit_contribution' => 4,
            ]],
            'independent_service_eligible' => false,
        ]);

        self::assertSame(4, $definition->contributionForCapacity('capacity.users', 3)?->perUnitContribution);
        self::assertNull($definition->contributionForCapacity('capacity.users', 2));
        self::assertSame('user', $definition->toArray()['capacity_contributions'][0]['measurement_unit']);
    }

    public function test_capacity_contribution_fits_the_published_maximum_quantity(): void
    {
        $base = [
            'addon_type' => 'capacity',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 1]],
            'entitlement_bindings' => [],
            'capacity_bindings' => [['capacity_reference' => 'capacity.users', 'capacity_version' => 3]],
            'independent_service_eligible' => false,
            'minimum_quantity' => 1,
            'maximum_quantity' => 4,
            'stackable' => true,
        ];
        $contribution = static fn (int $perUnit): array => [[
            'capacity_reference' => 'capacity.users', 'capacity_version' => 3,
            'measurement_unit' => 'user', 'composition' => 'additive', 'per_unit_contribution' => $perUnit,
        ]];

        try {
            CommercialAddonDefinition::fromArray([...$base,
                'capacity_contributions' => $contribution(intdiv(PHP_INT_MAX, 4) + 1)]);
            self::fail('A capacity contribution that overflows at the published maximum quantity was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial Add-on capacity contribution exceeds its quantity range.',
                $exception->getMessage());
        }

        $boundary = CommercialAddonDefinition::fromArray([...$base,
            'capacity_contributions' => $contribution(intdiv(PHP_INT_MAX, 4))]);
        self::assertSame(intdiv(PHP_INT_MAX, 4),
            $boundary->contributionForCapacity('capacity.users', 3)?->perUnitContribution);
    }

    public function test_legacy_capacity_addon_without_contribution_keeps_its_historical_definition(): void
    {
        $definition = CommercialAddonDefinition::fromArray([
            'addon_type' => 'capacity',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 1]],
            'entitlement_bindings' => [],
            'capacity_bindings' => [['capacity_reference' => 'capacity.users', 'capacity_version' => 1]],
            'independent_service_eligible' => false,
        ]);

        self::assertSame([], $definition->capacityContributions);
        self::assertNull($definition->contributionForCapacity('capacity.users', 1));
        self::assertArrayNotHasKey('capacity_contributions', $definition->toArray());
    }

    public function test_incomplete_or_unbound_capacity_contribution_is_rejected(): void
    {
        $base = [
            'addon_type' => 'capacity',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 1]],
            'entitlement_bindings' => [],
            'capacity_bindings' => [['capacity_reference' => 'capacity.users', 'capacity_version' => 3]],
            'independent_service_eligible' => false,
        ];
        foreach ([
            [...$base, 'capacity_contributions' => []],
            [...$base, 'capacity_contributions' => [[
                'capacity_reference' => 'capacity.users', 'capacity_version' => 2,
                'measurement_unit' => 'user', 'composition' => 'additive', 'per_unit_contribution' => 4,
            ]]],
            [...$base, 'capacity_contributions' => [[
                'capacity_reference' => 'capacity.users', 'capacity_version' => 3,
                'measurement_unit' => 'user', 'composition' => 'formula', 'per_unit_contribution' => 4,
            ]]],
        ] as $invalid) {
            try {
                CommercialAddonDefinition::fromArray($invalid);
                self::fail('An invalid Add-on capacity contribution was accepted.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_quantity_policy_is_explicit_and_bounds_purchase_quantity(): void
    {
        $definition = CommercialAddonDefinition::fromArray([
            'addon_type' => 'feature',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 1]],
            'entitlement_bindings' => [['entitlement_reference' => 'feature.audit', 'entitlement_version' => 1]],
            'capacity_bindings' => [],
            'independent_service_eligible' => false,
            'minimum_quantity' => 2,
            'maximum_quantity' => 5,
            'stackable' => true,
        ]);

        self::assertTrue($definition->permitsQuantity(2));
        self::assertTrue($definition->permitsQuantity(5));
        self::assertFalse($definition->permitsQuantity(1));
        self::assertFalse($definition->permitsQuantity(6));
        self::assertSame(2, $definition->toArray()['minimum_quantity']);
        self::assertSame(5, $definition->toArray()['maximum_quantity']);
        self::assertTrue($definition->toArray()['stackable']);
    }

    public function test_legacy_quantity_policy_defaults_to_one_nonstackable_purchase(): void
    {
        $definition = CommercialAddonDefinition::fromArray([
            'addon_type' => 'feature',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 1]],
            'entitlement_bindings' => [['entitlement_reference' => 'feature.audit', 'entitlement_version' => 1]],
            'capacity_bindings' => [],
            'independent_service_eligible' => false,
        ]);

        self::assertSame(1, $definition->minimumQuantity);
        self::assertSame(1, $definition->maximumQuantity);
        self::assertFalse($definition->stackable);
        self::assertSame(1, $definition->toArray()['maximum_quantity']);
    }

    public function test_incomplete_or_invalid_quantity_policy_is_rejected(): void
    {
        $base = [
            'addon_type' => 'feature',
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.plan', 'product_version' => 1]],
            'entitlement_bindings' => [['entitlement_reference' => 'feature.audit', 'entitlement_version' => 1]],
            'capacity_bindings' => [],
            'independent_service_eligible' => false,
        ];

        $rejectedPolicies = 0;
        foreach ([
            [...$base, 'maximum_quantity' => 3],
            [...$base, 'minimum_quantity' => 3, 'maximum_quantity' => 2, 'stackable' => true],
            [...$base, 'minimum_quantity' => 1, 'maximum_quantity' => 3, 'stackable' => 'yes'],
        ] as $invalid) {
            try {
                CommercialAddonDefinition::fromArray($invalid);
                self::fail('An incomplete or invalid Add-on quantity policy was accepted.');
            } catch (InvalidArgumentException) {
                $rejectedPolicies++;
            }
        }
        self::assertSame(3, $rejectedPolicies);
    }
}
