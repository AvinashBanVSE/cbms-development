<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialAddonState;
use App\Application\Commercial\CommercialAddonType;
use App\Application\Commercial\CommercialCatalogueDefinition;
use App\Application\Commercial\CommercialCatalogueDefinitionStore;
use App\Application\Commercial\CommercialCatalogueRecordState;
use App\Application\Commercial\CommercialCatalogueRecordType;
use App\Application\Commercial\CommercialCatalogueVersionState;
use App\Application\Commercial\CommercialEntitlementEligibilityResolver;
use App\Application\Commercial\CommercialEntitlementEligibilityState;
use App\Application\Commercial\CommercialEntitlementLimit;
use App\Application\Commercial\CommercialPurchasedAddonDefinition;
use App\Application\Commercial\CommercialPurchasedAddonStore;
use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use App\Application\Commercial\CommercialSubscriptionRenewalDefinition;
use App\Application\Commercial\CommercialSubscriptionState;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\CommercialSubscriptionTestSupport;
use Tests\TestCase;

final class CommercialEntitlementEligibilityResolverTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_resolves_effective_entitlement_only_from_current_published_product_and_subscription(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Effective, $resolved->state);
        self::assertSame('boolean', $resolved->definition?->valueType);
        self::assertTrue($resolved->compose(['base' => true, 'addon' => true]));
        self::assertSame(['catalogue:1', 'product:1'], $resolved->sources);
    }

    public function test_entitlement_resolution_serializes_subscription_and_purchased_addon_state(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        $queries = [];
        DB::listen(function (QueryExecuted $query) use (&$queries): void {
            $sql = strtolower($query->sql);
            if (str_contains($sql, 'commercial_subscriptions')
                || str_contains($sql, 'pg_advisory_xact_lock')) {
                $queries[] = $sql;
            }
        });

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Effective, $resolved->state);
        self::assertTrue(collect($queries)->contains(static fn (string $sql): bool => str_contains($sql, 'for update')));
        self::assertTrue(collect($queries)->contains(static fn (string $sql): bool => str_contains($sql, 'pg_advisory_xact_lock')));
    }

    public function test_existing_subscription_keeps_published_product_entitlement_after_product_and_entitlement_sale_deactivation(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $productId = DB::table('commercial_catalogues')->where('stable_reference', 'customer.entitled-plan')->value('id');
        $entitlementId = DB::table('commercial_catalogues')->where('stable_reference', 'feature.portal')->value('id');
        self::assertIsString($productId);
        self::assertIsString($entitlementId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($productId),
            CommercialCatalogueRecordState::Inactive, $actor, 'preserve existing subscription Product entitlement');
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($entitlementId),
            CommercialCatalogueRecordState::Inactive, $actor, 'preserve existing subscription Entitlement contract');

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Effective, $resolved->state);
        self::assertSame(['catalogue:1', 'product:1'], $resolved->sources);
    }

    public function test_product_binding_keeps_the_exact_configured_value_after_a_later_entitlement_version(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement(5);
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $version = $catalogue->registerNextDraftVersion(CommercialCatalogueRecordType::Entitlement,
            'feature.portal', [
                'value_type' => 'integer', 'unit' => 'seat', 'context' => 'customer',
                'composition' => 'maximum', 'configured_value' => ['state' => 'finite', 'value' => 7],
            ], $actor, 'register later entitlement value version');
        $catalogue->transitionVersion($version, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish later entitlement value version');

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Effective, $resolved->state);
        self::assertSame(5, $resolved->configuredValue());
        self::assertNotSame(CommercialEntitlementLimit::Missing, $resolved->configuredValue());
    }

    public function test_suspended_subscription_is_restricted_and_unlisted_entitlement_is_not_applicable(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        $store = CommercialSubscriptionTestSupport::store($this);
        $store->transition($subscription, 2, CommercialSubscriptionState::Suspended, $actor, 'suspend subscription');

        self::assertSame(CommercialEntitlementEligibilityState::Restricted,
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal')->state);
        self::assertSame(CommercialEntitlementEligibilityState::Missing,
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.missing')->state);
    }

    public function test_unresolved_product_restrictions_fail_closed_for_entitlement_eligibility(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        $catalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.entitled-plan')->value('id');
        DB::table('commercial_catalogue_versions')->where('catalogue_id', $catalogueId)->update([
            'definition' => json_encode([
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => ['feature.portal'],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => ['commercial.restriction.pending'], 'override_references' => [],
            ], JSON_THROW_ON_ERROR),
        ]);

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Restricted, $resolved->state);
        self::assertSame('Independent Product restriction evaluation is unavailable.', $resolved->reason);
    }

    public function test_unresolved_product_overrides_fail_closed_for_entitlement_eligibility(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        $catalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.entitled-plan')->value('id');
        DB::table('commercial_catalogue_versions')->where('catalogue_id', $catalogueId)->update([
            'definition' => json_encode([
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => ['feature.portal'],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => ['commercial.override.pending'],
            ], JSON_THROW_ON_ERROR),
        ]);

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Restricted, $resolved->state);
        self::assertSame('Authorized Product override evaluation is unavailable.', $resolved->reason);
    }

    public function test_trial_and_grace_entitlements_require_explicit_accepted_term_policy(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        $resolver = new CommercialEntitlementEligibilityResolver;
        foreach ([
            CommercialSubscriptionState::Trial->value => 'trial_entitlement_references',
            CommercialSubscriptionState::GracePeriod->value => 'grace_entitlement_references',
        ] as $state => $policyKey) {
            $terms = ['terms_reference' => 'approved.terms.v1', $policyKey => ['feature.portal']];
            if ($state === CommercialSubscriptionState::GracePeriod->value) {
                $terms['grace_effective_from'] = '2030-01-01T00:00:00Z';
                $terms['grace_effective_until'] = '2030-01-08T00:00:00Z';
                $this->travelTo(new DateTimeImmutable('2030-01-01T00:00:00Z'));
            }
            $this->setSubscriptionStateAndTerms($subscription, CommercialSubscriptionState::from($state), $terms);
            self::assertSame(CommercialEntitlementEligibilityState::Effective,
                $resolver->resolve($subscription, 'feature.portal')->state);

            $terms[$policyKey] = [];
            $this->setSubscriptionStateAndTerms($subscription, CommercialSubscriptionState::from($state), $terms);
            self::assertSame(CommercialEntitlementEligibilityState::NotApplicable,
                $resolver->resolve($subscription, 'feature.portal')->state);
        }
    }

    public function test_trial_or_grace_without_accepted_entitlement_policy_fails_closed(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        $this->setSubscriptionStateAndTerms($subscription, CommercialSubscriptionState::Trial,
            ['terms_reference' => 'approved.terms.v1']);

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Missing, $resolved->state);
        self::assertSame('Trial or Grace entitlement policy is unavailable.', $resolved->reason);
    }

    public function test_grace_entitlement_expires_at_its_accepted_cutoff(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        $this->travelTo(new DateTimeImmutable('2030-01-08T00:00:00Z'));
        $this->setSubscriptionStateAndTerms($subscription, CommercialSubscriptionState::GracePeriod, [
            'terms_reference' => 'approved.terms.v1',
            'grace_entitlement_references' => ['feature.portal'],
            'grace_effective_from' => '2030-01-01T00:00:00Z',
            'grace_effective_until' => '2030-01-08T00:00:00Z',
        ]);

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::NotApplicable, $resolved->state);
        self::assertSame('Grace period is outside its accepted effective window.', $resolved->reason);
    }

    public function test_missing_subscription_and_empty_reference_fail_closed(): void
    {
        $resolver = new CommercialEntitlementEligibilityResolver;
        self::assertSame(CommercialEntitlementEligibilityState::Missing,
            $resolver->resolve(CanonicalIdentifier::generate(), 'feature.portal')->state);

        $this->expectExceptionMessage('Commercial entitlement reference is unavailable.');
        $resolver->resolve(CanonicalIdentifier::generate(), '');
    }

    public function test_subscription_outside_its_current_term_is_not_applicable(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'effective_until' => now()->subMinute(),
        ]);

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::NotApplicable, $resolved->state);
        self::assertSame(['catalogue:1'], $resolved->sources);
    }

    public function test_changed_accepted_terms_without_a_matching_fingerprint_are_rejected(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'accepted_terms' => json_encode(['terms_reference' => 'changed.terms.v2'], JSON_THROW_ON_ERROR),
        ]);

        $this->expectExceptionMessage('Subscription accepted terms integrity check failed.');
        (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');
    }

    public function test_cancelled_subscription_has_no_entitlement_eligibility(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        $this->travelTo(new DateTimeImmutable('2030-01-01T00:00:00Z'));
        CommercialSubscriptionTestSupport::cancelAtTermEnd($this, $subscription, 2, $actor, 'cancel subscription');

        self::assertSame(CommercialEntitlementEligibilityState::NotApplicable,
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal')->state);
    }

    public function test_subscription_with_a_missing_published_product_is_missing_eligibility(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'product_reference' => 'customer.missing-plan',
        ]);

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Missing, $resolved->state);
        self::assertSame('Subscription product is unavailable.', $resolved->reason);
    }

    public function test_pending_activation_subscription_has_no_entitlement_eligibility(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'state' => CommercialSubscriptionState::PendingActivation->value,
        ]);

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::NotApplicable, $resolved->state);
        self::assertSame('Subscription state has no entitlement eligibility.', $resolved->reason);
    }

    public function test_published_product_without_the_requested_entitlement_is_not_applicable(): void
    {
        [, $subscription] = $this->subscriptionWithEntitlement();
        $catalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.entitled-plan')->value('id');
        DB::table('commercial_catalogue_versions')->where('catalogue_id', $catalogueId)->update([
            'definition' => json_encode([
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => [],
            ], JSON_THROW_ON_ERROR),
        ]);

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::NotApplicable, $resolved->state);
        self::assertSame('Entitlement is not included in the published product.', $resolved->reason);
    }

    public function test_base_product_keeps_its_exact_entitlement_version_after_catalogue_advancement(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $entitlementId = DB::table('commercial_catalogues')->where('stable_reference', 'feature.portal')
            ->value('id');
        self::assertIsString($entitlementId);
        $entitlementVersionId = DB::table('commercial_catalogue_versions')->where('catalogue_id', $entitlementId)
            ->where('version', 1)->value('id');
        self::assertIsString($entitlementVersionId);

        $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Entitlement, 'feature.portal', 2,
            ['value_type' => 'boolean', 'unit' => 'newly-published-unit', 'context' => 'customer',
                'composition' => 'boolean'],
        ), $actor, 'register next feature entitlement version');
        $catalogue->transitionVersion(CanonicalIdentifier::fromString($entitlementVersionId), 1,
            CommercialCatalogueVersionState::Published, $actor, 'publish next feature entitlement version');

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.portal');

        self::assertSame(CommercialEntitlementEligibilityState::Effective, $resolved->state);
        self::assertNotNull($resolved->definition);
        self::assertSame('enabled', $resolved->definition->unit);
        self::assertSame(1, filter_var(DB::table('commercial_product_entitlement_bindings')
            ->join('commercial_catalogue_versions', 'commercial_catalogue_versions.id', '=',
                'commercial_product_entitlement_bindings.product_version_id')
            ->where('commercial_catalogue_versions.catalogue_id', DB::table('commercial_catalogues')
                ->where('stable_reference', 'customer.entitled-plan')->value('id'))
            ->where('commercial_product_entitlement_bindings.entitlement_reference', 'feature.portal')
            ->value('entitlement_version'), FILTER_VALIDATE_INT));
    }

    public function test_active_purchased_addon_keeps_its_exact_entitlement_version_after_catalogue_advancement(): void
    {
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Entitlement, 'feature.analytics', 1,
            ['value_type' => 'boolean', 'unit' => 'enabled', 'context' => 'customer', 'composition' => 'boolean'],
        ), $actor, 'register add-on feature entitlement');
        $entitlement = DB::table('commercial_catalogues')->where('stable_reference', 'feature.analytics')->value('id');
        self::assertIsString($entitlement);
        $catalogue->transitionVersion(CanonicalIdentifier::fromString($entitlement), 1,
            CommercialCatalogueVersionState::Published, $actor, 'publish add-on feature entitlement');
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($entitlement),
            CommercialCatalogueRecordState::Active, $actor, 'activate add-on feature entitlement');

        $addon = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.feature.analytics', 1,
            ['addon_type' => 'feature', 'eligible_families' => ['customer'],
                'compatible_products' => [['product_reference' => 'customer.entitled-plan', 'product_version' => 1]],
                'entitlement_bindings' => [['entitlement_reference' => 'feature.analytics', 'entitlement_version' => 1]],
                'capacity_bindings' => [],
                'independent_service_eligible' => false, 'minimum_quantity' => 1, 'maximum_quantity' => 5,
                'stackable' => true],
        ), $actor, 'register compatible feature add-on');
        $catalogue->transitionVersion($addon, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish compatible feature add-on');
        $addonId = DB::table('commercial_catalogues')->where('stable_reference', 'addon.feature.analytics')->value('id');
        self::assertIsString($addonId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($addonId),
            CommercialCatalogueRecordState::Active, $actor, 'activate compatible feature add-on');

        $purchased = new CommercialPurchasedAddonStore($this);
        $purchasedAddon = $purchased->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:entitled-1', 'commercial-account:entitled-1',
            'addon.feature.analytics', 1, 'addon:entitlement-resolver', $subscription, null,
            ['terms_reference' => 'accepted.addon.v1', 'quantity' => 1],
            new DateTimeImmutable('2020-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        ), $actor, 'accept compatible feature add-on');
        $purchased->transition($purchasedAddon, 1, CommercialAddonState::Active,
            $actor, 'activate compatible feature add-on');
        $stackedAddon = $purchased->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:entitled-1', 'commercial-account:entitled-1',
            'addon.feature.analytics', 1, 'addon:entitlement-resolver:stacked', $subscription, null,
            ['terms_reference' => 'accepted.addon.v1', 'quantity' => 2],
            new DateTimeImmutable('2020-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        ), $actor, 'accept stackable feature add-on quantity');
        $purchased->transition($stackedAddon, 1, CommercialAddonState::Active,
            $actor, 'activate stackable feature add-on quantity');

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics');
        self::assertSame(CommercialEntitlementEligibilityState::Effective, $resolved->state);
        $sources = [
            'addon:'.$purchasedAddon->value.':addon.feature.analytics:1:1:entitlement:feature.analytics:1',
            'addon:'.$stackedAddon->value.':addon.feature.analytics:1:2:entitlement:feature.analytics:1',
        ];
        sort($sources);
        self::assertSame(['catalogue:1', 'product:1', ...$sources], $resolved->sources);
        self::assertTrue($resolved->compose([$sources[0] => true, $sources[1] => true]));

        $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Entitlement, 'feature.analytics', 2,
            ['value_type' => 'boolean', 'unit' => 'newly-published-unit', 'context' => 'customer',
                'composition' => 'boolean'],
        ), $actor, 'advance feature entitlement catalogue');
        $catalogue->transitionVersion(CanonicalIdentifier::fromString($entitlement), 2,
            CommercialCatalogueVersionState::Published, $actor, 'publish advanced feature entitlement');
        $advanced = (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics');
        self::assertSame(CommercialEntitlementEligibilityState::Effective, $advanced->state);
        self::assertNotNull($advanced->definition);
        self::assertSame('enabled', $advanced->definition->unit);
        $advancedSources = [
            'addon:'.$purchasedAddon->value.':addon.feature.analytics:1:1:entitlement:feature.analytics:1',
            'addon:'.$stackedAddon->value.':addon.feature.analytics:1:2:entitlement:feature.analytics:1',
        ];
        sort($advancedSources);
        self::assertSame($advancedSources, $advanced->sources);

        $storedTerms = DB::table('commercial_purchased_addons')->where('id', $stackedAddon->value)
            ->first(['accepted_terms', 'accepted_terms_fingerprint']);
        self::assertNotNull($storedTerms);
        $outOfBounds = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:entitled-1', 'commercial-account:entitled-1',
            'addon.feature.analytics', 1, 'addon:entitlement-resolver:stacked', $subscription, null,
            ['terms_reference' => 'accepted.addon.v1', 'quantity' => 6],
            new DateTimeImmutable('2020-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );
        DB::table('commercial_purchased_addons')->where('id', $stackedAddon->value)->update([
            'accepted_terms' => json_encode($outOfBounds->acceptedTerms, JSON_THROW_ON_ERROR),
            'accepted_terms_fingerprint' => $outOfBounds->termsFingerprint(),
        ]);
        try {
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics');
            self::fail('An out-of-bounds purchased add-on quantity contributed entitlement.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on quantity is outside its published bounds.', $exception->getMessage());
        }
        DB::table('commercial_purchased_addons')->where('id', $stackedAddon->value)->update([
            'accepted_terms' => $storedTerms->accepted_terms,
            'accepted_terms_fingerprint' => $storedTerms->accepted_terms_fingerprint,
        ]);
        $overLimitStack = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:entitled-1', 'commercial-account:entitled-1',
            'addon.feature.analytics', 1, 'addon:entitlement-resolver:stacked', $subscription, null,
            ['terms_reference' => 'accepted.addon.v1', 'quantity' => 5],
            new DateTimeImmutable('2020-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );
        DB::table('commercial_purchased_addons')->where('id', $stackedAddon->value)->update([
            'accepted_terms' => json_encode($overLimitStack->acceptedTerms, JSON_THROW_ON_ERROR),
            'accepted_terms_fingerprint' => $overLimitStack->termsFingerprint(),
        ]);
        try {
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics');
            self::fail('An over-limit stack contributed entitlement.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on stack exceeds its published policy.', $exception->getMessage());
        }
        DB::table('commercial_purchased_addons')->where('id', $stackedAddon->value)->update([
            'accepted_terms' => $storedTerms->accepted_terms,
            'accepted_terms_fingerprint' => $storedTerms->accepted_terms_fingerprint,
        ]);

        $purchased->transition($purchasedAddon, 2, CommercialAddonState::Suspended, $actor,
            'suspend accepted feature add-on');
        $remainingAddonEligibility = (new CommercialEntitlementEligibilityResolver)
            ->resolve($subscription, 'feature.analytics');
        self::assertContains($sources[1], $remainingAddonEligibility->sources);
        $purchased->transition($stackedAddon, 2, CommercialAddonState::Suspended, $actor,
            'suspend remaining feature add-on');
        self::assertSame(CommercialEntitlementEligibilityState::NotApplicable,
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics')->state);
        $purchased->transition($purchasedAddon, 3, CommercialAddonState::Active, $actor,
            'restore accepted feature add-on');
        $purchased->transition($stackedAddon, 3, CommercialAddonState::Active, $actor,
            'restore stacked feature add-on');
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($addonId),
            CommercialCatalogueRecordState::Inactive, $actor, 'stop new sales of accepted feature add-on');
        self::assertSame(CommercialEntitlementEligibilityState::Effective,
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics')->state);

        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $subscriptions->transition($subscription, 2, CommercialSubscriptionState::Suspended, $actor,
            'restrict base subscription without mutating add-on');
        self::assertSame(CommercialAddonState::Active->value, $purchased->snapshot($purchasedAddon)['state']);
        self::assertSame(CommercialAddonState::Active->value, $purchased->snapshot($stackedAddon)['state']);
        self::assertSame(CommercialEntitlementEligibilityState::Restricted,
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics')->state);
        $subscriptions->transition($subscription, 3, CommercialSubscriptionState::Active, $actor,
            'restore base subscription with eligible add-ons');
        self::assertSame(CommercialEntitlementEligibilityState::Effective,
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics')->state);

        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00+00:00'));
        self::assertSame(CommercialEntitlementEligibilityState::NotApplicable,
            (new CommercialEntitlementEligibilityResolver)->resolve($subscription, 'feature.analytics')->state);
    }

    public function test_compatible_addon_survives_renewal_and_rejects_cross_context_lineage(): void
    {
        $this->travelTo(new DateTimeImmutable('2029-12-31T23:59:00+00:00'));
        [$actor, $subscription] = $this->subscriptionWithEntitlement();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $entitlement = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Entitlement, 'feature.analytics', 1,
            ['value_type' => 'boolean', 'unit' => 'enabled', 'context' => 'customer', 'composition' => 'boolean'],
        ), $actor, 'register renewal-lineage Add-on Entitlement');
        $catalogue->transitionVersion($entitlement, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish renewal-lineage Add-on Entitlement');
        $entitlementId = DB::table('commercial_catalogues')->where('stable_reference', 'feature.analytics')->value('id');
        self::assertIsString($entitlementId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($entitlementId),
            CommercialCatalogueRecordState::Active, $actor, 'activate renewal-lineage Add-on Entitlement');
        $addonVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.feature.analytics', 1,
            ['addon_type' => 'feature', 'eligible_families' => ['customer'],
                'compatible_products' => [['product_reference' => 'customer.entitled-plan', 'product_version' => 1]],
                'entitlement_bindings' => [['entitlement_reference' => 'feature.analytics', 'entitlement_version' => 1]],
                'capacity_bindings' => [], 'independent_service_eligible' => false,
                'minimum_quantity' => 1, 'maximum_quantity' => 1, 'stackable' => false],
        ), $actor, 'register renewal-lineage feature Add-on');
        $catalogue->transitionVersion($addonVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish renewal-lineage feature Add-on');
        $addonId = DB::table('commercial_catalogues')->where('stable_reference', 'addon.feature.analytics')->value('id');
        self::assertIsString($addonId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($addonId),
            CommercialCatalogueRecordState::Active, $actor, 'activate renewal-lineage feature Add-on');

        $addons = new CommercialPurchasedAddonStore($this);
        $addon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:entitled-1', 'commercial-account:entitled-1',
            'addon.feature.analytics', 1, 'addon:renewal-lineage:feature', $subscription, null,
            ['terms_reference' => 'accepted.addon.renewal-lineage'],
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2031-01-01T00:00:00+00:00'),
        ), $actor, 'create feature Add-on spanning base renewal');
        $addons->transition($addon, 1, CommercialAddonState::Active,
            $actor, 'activate feature Add-on spanning base renewal');

        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $renewal = $subscriptions->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
            $subscription,
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer, 'organization:entitled-1', 'commercial-account:entitled-1',
                'customer.entitled-plan', 1, ['terms_reference' => 'approved.renewal.v1'],
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2031-01-01T00:00:00+00:00'),
            ),
        ), $actor, 'schedule compatible base renewal');
        $this->travelTo(new DateTimeImmutable('2030-01-01T00:00:00+00:00'));
        CommercialSubscriptionTestSupport::activate($subscriptions, $renewal, 1, $actor,
            'activate compatible base renewal');

        $resolved = (new CommercialEntitlementEligibilityResolver)->resolve($renewal, 'feature.analytics');
        self::assertSame(CommercialEntitlementEligibilityState::Effective, $resolved->state);
        self::assertSame([
            'catalogue:1', 'product:1',
            'addon:'.$addon->value.':addon.feature.analytics:1:1:entitlement:feature.analytics:1',
        ], $resolved->sources);

        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:other-entitled', 'main-portal:direct',
        ), $actor, 'register unrelated renewal-lineage account');
        $otherSubscription = $subscriptions->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:other-entitled',
            'commercial-account:other-entitled', 'customer.entitled-plan', 1,
            ['terms_reference' => 'approved.other.v1'],
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2031-01-01T00:00:00+00:00'),
        ), $actor, 'create unrelated subscription for lineage boundary');
        CommercialSubscriptionTestSupport::activate($subscriptions, $otherSubscription, 1, $actor,
            'activate unrelated subscription for lineage boundary');
        DB::table('commercial_subscriptions')->where('id', $renewal->value)->update([
            'replaces_subscription_id' => $otherSubscription->value,
        ]);

        $this->expectExceptionMessage('Commercial subscription replacement lineage is unavailable.');
        (new CommercialEntitlementEligibilityResolver)->resolve($renewal, 'feature.analytics');
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier} */
    private function subscriptionWithEntitlement(?int $configuredValue = null): array
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $entitlement = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Entitlement, 'feature.portal', 1,
            $configuredValue === null
                ? ['value_type' => 'boolean', 'unit' => 'enabled', 'context' => 'customer', 'composition' => 'boolean']
                : ['value_type' => 'integer', 'unit' => 'seat', 'context' => 'customer', 'composition' => 'maximum',
                    'configured_value' => ['state' => 'finite', 'value' => $configuredValue]],
        ), $actor, 'register entitlement');
        $catalogue->transitionVersion($entitlement, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish entitlement');
        $entitlementCatalogueValue = DB::table('commercial_catalogues')
            ->where('stable_reference', 'feature.portal')->value('id');
        self::assertIsString($entitlementCatalogueValue);
        $entitlementCatalogue = CanonicalIdentifier::fromString($entitlementCatalogueValue);
        $catalogue->transitionCatalogue($entitlementCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate entitlement');

        $product = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.entitled-plan', 1,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => ['feature.portal'],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => ['feature'],
                'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register entitled product');
        $catalogue->transitionVersion($product, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish entitled product');
        $productCatalogueValue = DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.entitled-plan')->value('id');
        self::assertIsString($productCatalogueValue);
        $productCatalogue = CanonicalIdentifier::fromString($productCatalogueValue);
        $catalogue->transitionCatalogue($productCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate entitled product');

        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:entitled-1', 'main-portal:direct',
        ), $actor, 'register entitlement commercial account');

        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $subscription = $subscriptions->createPending(
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer, 'organization:entitled-1', 'commercial-account:entitled-1',
                'customer.entitled-plan', 1, ['terms_reference' => 'approved.terms.v1'],
                new DateTimeImmutable('2020-01-01T00:00:00+00:00'), new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ), $actor, 'create entitled subscription');
        CommercialSubscriptionTestSupport::activate($subscriptions, $subscription, 1, $actor,
            'activate entitled subscription');

        return [$actor, $subscription];
    }

    /** @param array<string,mixed> $terms */
    private function setSubscriptionStateAndTerms(
        CanonicalIdentifier $subscription,
        CommercialSubscriptionState $state,
        array $terms,
    ): void {
        $definition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:entitled-1', 'commercial-account:entitled-1',
            'customer.entitled-plan', 1, $terms,
            new DateTimeImmutable('2020-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        );
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'state' => $state->value,
            'accepted_terms' => $definition->canonicalTerms(),
            'accepted_terms_fingerprint' => $definition->termsFingerprint(),
        ]);
    }
}
