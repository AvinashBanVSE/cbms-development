<?php

declare(strict_types=1);

namespace Tests\Feature\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialCatalogueDefinition;
use App\Application\Commercial\CommercialCatalogueDefinitionStore;
use App\Application\Commercial\CommercialCatalogueRecordType;
use App\Application\Commercial\CommercialCatalogueVersionState;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class CommercialAddonCapacityPublicationTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_capacity_addon_publication_requires_contribution_for_exact_capacity_version_and_unit(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $capacity = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity, 'capacity.seats', 1,
            ['kind' => 'client', 'measurement_reference' => 'measurement.seats',
                'reservation_reference' => 'pool.seats', 'restriction_references' => [], 'measurement_unit' => 'seat'],
        ), $actor, 'register capacity version');
        $catalogue->transitionVersion($capacity, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish capacity version');

        $product = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.seat-plan', 1,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => ['capacity.seats'], 'compatibility_references' => [],
                'allowed_addon_types' => ['capacity', 'service'], 'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register compatible product');
        $catalogue->transitionVersion($product, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish compatible product');

        $missing = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.seats.missing-contribution', 1,
            $this->addonDefinition([]),
        ), $actor, 'register incomplete capacity Add-on');
        try {
            $catalogue->transitionVersion($missing, 1, CommercialCatalogueVersionState::Published, $actor,
                'reject capacity Add-on without contribution');
            self::fail('A capacity Add-on without its versioned contribution was published.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('capacity contribution', strtolower($exception->getMessage()));
        }
        self::assertSame('draft', DB::table('commercial_catalogue_versions')
            ->where('id', $missing->value)->value('state'));

        $serviceWithoutContribution = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.service.seats.missing-contribution', 1,
            $this->addonDefinition([], 'service'),
        ), $actor, 'register service Add-on with incomplete capacity binding');
        try {
            $catalogue->transitionVersion($serviceWithoutContribution, 1, CommercialCatalogueVersionState::Published, $actor,
                'reject Add-on capacity binding without contribution');
            self::fail('A published Add-on with a Capacity binding but no contribution was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('capacity contribution', strtolower($exception->getMessage()));
        }
        self::assertSame('draft', DB::table('commercial_catalogue_versions')
            ->where('id', $serviceWithoutContribution->value)->value('state'));

        $serviceWithContribution = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.service.seats.valid', 1,
            $this->addonDefinition([[
                'capacity_reference' => 'capacity.seats', 'capacity_version' => 1,
                'measurement_unit' => 'seat', 'composition' => 'additive', 'per_unit_contribution' => 1,
            ]], 'service'),
        ), $actor, 'register service Add-on with exact capacity contribution');
        $catalogue->transitionVersion($serviceWithContribution, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish service Add-on with exact capacity contribution');
        self::assertSame('published', DB::table('commercial_catalogue_versions')
            ->where('id', $serviceWithContribution->value)->value('state'));

        $wrongUnit = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.seats.wrong-unit', 1,
            $this->addonDefinition([[
                'capacity_reference' => 'capacity.seats', 'capacity_version' => 1,
                'measurement_unit' => 'user', 'composition' => 'additive', 'per_unit_contribution' => 2,
            ]]),
        ), $actor, 'register mismatched capacity Add-on');
        try {
            $catalogue->transitionVersion($wrongUnit, 1, CommercialCatalogueVersionState::Published, $actor,
                'reject Add-on capacity unit mismatch');
            self::fail('A capacity Add-on contribution with a mismatched unit was published.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('exact published capacity version and unit', strtolower($exception->getMessage()));
        }
        self::assertSame('draft', DB::table('commercial_catalogue_versions')
            ->where('id', $wrongUnit->value)->value('state'));

        $valid = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.seats.valid', 1,
            $this->addonDefinition([[
                'capacity_reference' => 'capacity.seats', 'capacity_version' => 1,
                'measurement_unit' => 'seat', 'composition' => 'additive', 'per_unit_contribution' => 2,
            ]]),
        ), $actor, 'register exact versioned capacity Add-on');
        $catalogue->transitionVersion($valid, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish exact versioned capacity Add-on');
        self::assertSame('published', DB::table('commercial_catalogue_versions')
            ->where('id', $valid->value)->value('state'));

        $productWithoutCapacity = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.basic-plan', 1,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [],
                'allowed_addon_types' => ['capacity'], 'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register Product without the bound Capacity');
        $catalogue->transitionVersion($productWithoutCapacity, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish Product without the bound Capacity');

        $incompatible = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.seats.incompatible-product', 1,
            $this->addonDefinition([[
                'capacity_reference' => 'capacity.seats', 'capacity_version' => 1,
                'measurement_unit' => 'seat', 'composition' => 'additive', 'per_unit_contribution' => 2,
            ]], productReference: 'customer.basic-plan'),
        ), $actor, 'register Add-on against Product without Capacity');
        try {
            $catalogue->transitionVersion($incompatible, 1, CommercialCatalogueVersionState::Published, $actor,
                'reject Add-on Capacity not bound by Product');
            self::fail('An Add-on published a Capacity contribution absent from its compatible Product version.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('capacity is unavailable for its compatible product version',
                strtolower($exception->getMessage()));
        }
        self::assertSame('draft', DB::table('commercial_catalogue_versions')
            ->where('id', $incompatible->value)->value('state'));
    }

    /** @param list<array{capacity_reference:string,capacity_version:int,measurement_unit:string,composition:string,per_unit_contribution:int}> $contributions
     * @return array<string,mixed>
     */
    private function addonDefinition(
        array $contributions,
        string $type = 'capacity',
        string $productReference = 'customer.seat-plan',
    ): array
    {
        return [
            'addon_type' => $type,
            'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => $productReference, 'product_version' => 1]],
            'entitlement_bindings' => [],
            'capacity_bindings' => [['capacity_reference' => 'capacity.seats', 'capacity_version' => 1]],
            'capacity_contributions' => $contributions,
            'independent_service_eligible' => false,
        ];
    }
}
