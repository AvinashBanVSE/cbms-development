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
}
