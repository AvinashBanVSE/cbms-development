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
use App\Application\Commercial\CommercialEventContracts;
use App\Application\Commercial\CommercialOrderExecutionEvidence;
use App\Application\Commercial\CommercialOrderStore;
use App\Application\Commercial\CommercialPurchasedAddonDefinition;
use App\Application\Commercial\CommercialPurchasedAddonStore;
use App\Application\Commercial\CommercialSubscriptionChangeDefinition;
use App\Application\Commercial\CommercialSubscriptionChangeStore;
use App\Application\Commercial\CommercialSubscriptionChangeType;
use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialSubscriptionActivationEvidenceVerifier;
use Tests\Support\CommercialSubscriptionTestSupport;
use Tests\TestCase;

final class CommercialSubscriptionChangeStoreTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private bool $denyCompletion = false;

    public function test_database_rejects_subscription_state_edges_outside_the_lifecycle_graph(): void
    {
        [$actor, $subscription] = $this->activeSubscription();

        try {
            DB::transaction(static function () use ($subscription): void {
                DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
                    'state' => 'pending_activation', 'revision' => 3,
                ]);
            });
            self::fail('The database accepted an Active to Pending Activation transition.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('Commercial subscription transition is unavailable',
                $exception->getMessage());
        }

        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame(2, DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('revision'));
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        if ($this->denyCompletion && $operation === 'commercial_orders.transition') {
            throw new InvalidArgumentException('Order completion denied.');
        }
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_amendment_cannot_create_an_order_without_defined_execution_semantics(): void
    {
        [$actor, $subscription] = $this->activeSubscription();
        $orders = new CommercialOrderStore($this);
        $changes = new CommercialSubscriptionChangeStore($orders);

        try {
            $changes->createDraft(new CommercialSubscriptionChangeDefinition(
                $subscription,
                CommercialSubscriptionChangeType::Amendment,
                ['terms_reference' => 'accepted.amendment.v1'],
                now()->toDateTimeImmutable(), null, 'subscription-change:undefined-amendment',
            ), $actor, 'reject amendment without execution contract');
            self::fail('An amendment with no defined execution semantics created a pending order.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Commercial subscription amendment execution contract is unavailable.',
                $exception->getMessage(),
            );
        }

        self::assertSame(0, DB::table('commercial_orders')->count());
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
    }

    public function test_executes_an_accepted_immediate_upgrade_and_replays_the_completed_order(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-07-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $activationVerifier = new AcceptingCommercialSubscriptionActivationEvidenceVerifier;
        $orders = new CommercialOrderStore($this, activationVerifier: $activationVerifier);
        $changes = new CommercialSubscriptionChangeStore($orders);
        $replacement = $this->replacementFor($subscription, 'customer.pro', 2,
            new DateTimeImmutable('2028-07-01T00:00:00Z'));
        $definition = new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Upgrade,
            ['product_reference' => 'customer.pro', 'product_version' => 2],
            null, null, 'subscription-change:upgrade-1', $replacement,
            [],
        );

        $order = $changes->createDraft($definition, $actor, 'schedule approved subscription upgrade');
        $targetId = DB::table('commercial_catalogues')->where('stable_reference', 'customer.pro')->value('id');
        self::assertIsString($targetId);
        (new CommercialCatalogueDefinitionStore($this))->transitionCatalogue(CanonicalIdentifier::fromString($targetId),
            CommercialCatalogueRecordState::Inactive, $actor, 'retire target sale after accepted draft');
        self::assertSame($order->value, $changes->createDraft($definition, $actor,
            'replay subscription upgrade')->value);
        self::assertSame('subscription.upgrade', DB::table('commercial_orders')->where('id', $order->value)
            ->value('operation_reference'));
        self::assertSame($subscription->value, DB::table('commercial_orders')->where('id', $order->value)
            ->value('accepted_terms->current_subscription_id'));
        $orders->submit($order, 1, $actor, 'submit pending upgrade');
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);
        $execution = new CommercialOrderExecutionEvidence(
            'subscription.upgrade', $fingerprint, 'result:upgrade-complete',
            'condition:accepted-payment', 'evidence:upgrade-payment',
        );
        self::assertSame(3, $orders->complete($order, 2, $execution, $actor, 'execute verified immediate upgrade'));
        $attempt = DB::table('execution_attempts')->where('owner', 'commercial')
            ->where('operation', 'commercial.order.complete')->where('context_key', 'order:'.$order->value)
            ->where('request_key', 'revision:2')->first();
        self::assertNotNull($attempt);
        $outbox = DB::table('durable_outbox')->where('attempt_id', $attempt->id)
            ->where('owner', 'commercial')->where('event', CommercialEventContracts::ORDER_COMPLETED)->first();
        self::assertNotNull($outbox);
        self::assertSame([
            'order_id' => $order->value,
            'operation_reference' => 'subscription.upgrade',
            'result_reference' => 'result:upgrade-complete',
        ], json_decode($outbox->payload, true, 512, JSON_THROW_ON_ERROR));
        self::assertSame(3, $orders->complete($order, 2, $execution, $actor, 'replay verified immediate upgrade'));
        self::assertSame(1, DB::table('durable_outbox')->where('attempt_id', $attempt->id)
            ->where('event', CommercialEventContracts::ORDER_COMPLETED)->count());
        $replacementRow = DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $subscription->value)->first();
        self::assertNotNull($replacementRow);
        self::assertSame('customer.pro', $replacementRow->product_reference);
        self::assertSame('active', $replacementRow->state);
        self::assertSame($replacement->termsFingerprint(), $replacementRow->accepted_terms_fingerprint);
        self::assertSame('expired', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame('completed', $orders->snapshot($order)['state']);
        self::assertCount(1, $activationVerifier->bindings);
        self::assertSame($subscription->value,
            $activationVerifier->bindings[0]->replacementCutover?->sourceSubscription->value);
        $sourceCutover = DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->where('revision', 2)->first();
        self::assertNotNull($sourceCutover);
        self::assertIsString($sourceCutover->snapshot);
        $sourceCutoverSnapshot = json_decode($sourceCutover->snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($sourceCutoverSnapshot);
        self::assertSame('immediate_upgrade_cutover', $sourceCutoverSnapshot['event']);
        self::assertSame($fingerprint, $sourceCutoverSnapshot['change_order_terms_fingerprint']);
        self::assertSame($replacementRow->id, $sourceCutoverSnapshot['replacement_subscription_id']);
    }

    public function test_upgrade_activation_verification_fails_closed_and_rolls_back_the_cutover(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-07-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $orders = new CommercialOrderStore($this);
        $order = (new CommercialSubscriptionChangeStore($orders))->createDraft(
            new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Upgrade,
                ['product_reference' => 'customer.pro', 'product_version' => 2],
                null, null, 'subscription-change:fail-closed-upgrade',
                $this->replacementFor($subscription, 'customer.pro', 2,
                    new DateTimeImmutable('2028-07-01T00:00:00Z')),
                [],
            ), $actor, 'create accepted upgrade without activation adapter',
        );
        $orders->submit($order, 1, $actor, 'submit accepted upgrade without activation adapter');
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);

        try {
            $orders->complete($order, 2, new CommercialOrderExecutionEvidence(
                'subscription.upgrade', $fingerprint, 'result:unverified-upgrade',
                'condition:accepted-payment', 'evidence:unverified-upgrade',
            ), $actor, 'reject unverified activation evidence');
            self::fail('A base upgrade activated without an authoritative verifier.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription activation evidence verification is unavailable.',
                $exception->getMessage());
        }

        self::assertSame('pending', $orders->snapshot($order)['state']);
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame(0, DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $subscription->value)->count());
    }

    public function test_immediate_upgrade_rejects_an_active_addon_incompatible_with_the_target_product(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-07-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription(allowFeatureAddon: true);
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $entitlement = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Entitlement, 'feature.change-test', 1,
            ['value_type' => 'boolean', 'unit' => 'enabled', 'context' => 'customer', 'composition' => 'boolean'],
        ), $actor, 'register upgrade Add-on entitlement');
        $catalogue->transitionVersion($entitlement, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish upgrade Add-on entitlement');
        $addonVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.feature.change-test', 1,
            ['addon_type' => 'feature', 'eligible_families' => ['customer'],
                'compatible_products' => [['product_reference' => 'customer.base', 'product_version' => 1]],
                'entitlement_bindings' => [['entitlement_reference' => 'feature.change-test', 'entitlement_version' => 1]],
                'capacity_bindings' => [], 'independent_service_eligible' => false,
                'minimum_quantity' => 1, 'maximum_quantity' => 1, 'stackable' => false],
        ), $actor, 'register base-only feature Add-on');
        $catalogue->transitionVersion($addonVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish base-only feature Add-on');
        $addonCatalogueId = DB::table('commercial_catalogues')->where('stable_reference', 'addon.feature.change-test')
            ->value('id');
        self::assertIsString($addonCatalogueId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($addonCatalogueId),
            CommercialCatalogueRecordState::Active, $actor, 'activate base-only feature Add-on');

        $addons = new CommercialPurchasedAddonStore($this);
        $addon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:customer-1', 'commercial-account:customer-1',
            'addon.feature.change-test', 1, 'addon:upgrade-incompatible:1', $subscription, null,
            ['terms_reference' => 'accepted.feature-addon.change-test'],
            new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-12-31T00:00:00Z'),
        ), $actor, 'create base-only feature Add-on');
        $addons->transition($addon, 1, CommercialAddonState::Active,
            $actor, 'activate base-only feature Add-on');

        $orders = new CommercialOrderStore($this,
            activationVerifier: new AcceptingCommercialSubscriptionActivationEvidenceVerifier);
        $changes = new CommercialSubscriptionChangeStore($orders);
        $order = $changes->createDraft(new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Upgrade,
            ['product_reference' => 'customer.pro', 'product_version' => 2],
            null, null, 'subscription-change:upgrade-incompatible-addon-1',
            $this->replacementFor($subscription, 'customer.pro', 2,
                new DateTimeImmutable('2028-07-01T00:00:00Z')),
            [],
        ), $actor, 'create upgrade with incompatible Add-on');
        $orders->submit($order, 1, $actor, 'submit upgrade with incompatible Add-on');
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);

        try {
            $orders->complete($order, 2, new CommercialOrderExecutionEvidence(
                'subscription.upgrade', $fingerprint, 'result:upgrade-incompatible-addon',
                'condition:accepted-payment', 'evidence:upgrade-incompatible-addon',
            ), $actor, 'reject upgrade until Add-on is resolved');
            self::fail('Immediate upgrade silently carried an incompatible active Add-on.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Existing purchased add-on requires explicit resolution before base subscription renewal.',
                $exception->getMessage(),
            );
        }

        self::assertSame(CommercialAddonType::Feature->value,
            DB::table('commercial_purchased_addons')->where('id', $addon->value)->value('addon_type'));
        self::assertSame('active', DB::table('commercial_purchased_addons')->where('id', $addon->value)->value('state'));
        self::assertSame('pending', $orders->snapshot($order)['state']);
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame(0, DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $subscription->value)->count());
    }

    public function test_upgrade_rejects_a_stale_source_revision_without_mutating_the_order_or_subscription(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-07-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $activationVerifier = new AcceptingCommercialSubscriptionActivationEvidenceVerifier;
        $orders = new CommercialOrderStore($this, activationVerifier: $activationVerifier);
        $order = (new CommercialSubscriptionChangeStore($orders))->createDraft(
            new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Upgrade,
                ['product_reference' => 'customer.pro', 'product_version' => 2],
                null, null, 'subscription-change:stale-upgrade-source',
                $this->replacementFor($subscription, 'customer.pro', 2,
                    new DateTimeImmutable('2028-07-01T00:00:00Z')),
                [],
            ), $actor, 'create upgrade before source revision changes',
        );
        $orders->submit($order, 1, $actor, 'submit upgrade before source revision changes');
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update(['revision' => 2]);

        try {
            $orders->complete($order, 2, new CommercialOrderExecutionEvidence(
                'subscription.upgrade', $fingerprint, 'result:stale-upgrade',
                'condition:accepted-payment', 'evidence:stale-upgrade',
            ), $actor, 'reject stale upgrade source');
            self::fail('An upgrade completed after its bound source revision changed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial upgrade source is unavailable.', $exception->getMessage());
        }

        self::assertSame('pending', $orders->snapshot($order)['state']);
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame(0, DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $subscription->value)->count());
        self::assertCount(0, $activationVerifier->bindings);
    }

    public function test_scheduled_cancellation_commits_both_histories_only_at_cutoff(): void
    {
        [$actor, $subscription] = $this->activeSubscription();
        $orders = new CommercialOrderStore($this);
        $change = new CommercialSubscriptionChangeStore($orders);
        $cutoff = new DateTimeImmutable('2028-12-31T00:00:00Z');
        $order = $change->createDraft(new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Cancellation, ['terms_reference' => 'accepted'],
            $cutoff, null, 'subscription-change:scheduled',
        ), $actor, 'cancel at term end');
        $orders->submit($order, 1, $actor, 'submit accepted cancellation');
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);
        $evidence = new CommercialOrderExecutionEvidence('subscription.cancellation', $fingerprint, 'result:cancel');
        $this->travelTo($cutoff->modify('-1 second'));
        try {
            $orders->complete($order, 2, $evidence, $actor, 'reject early execution');
            self::fail('Subscription cancelled early.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('execution window', $error->getMessage());
        }
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        $this->travelTo($cutoff);
        $this->denyCompletion = true;
        try {
            $orders->complete($order, 2, $evidence, $actor, 'deny final order change');
            self::fail('Order completion bypassed authority.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Order completion denied.', $error->getMessage());
        }
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame(2, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)->count());
        self::assertSame('pending', $orders->snapshot($order)['state']);
        $this->denyCompletion = false;
        self::assertSame(3, $orders->complete($order, 2, $evidence, $actor, 'execute cancellation'));
        self::assertSame('completed', $orders->snapshot($order)['state']);
        self::assertSame('cancelled', DB::table('commercial_subscription_history')
            ->where('subscription_id', $subscription->value)->where('revision', 3)->value('to_state'));
        self::assertSame(3, DB::table('commercial_order_history')->where('order_id', $order->value)->count());
        $this->denyCompletion = true;
        try {
            $orders->complete($order, 2, $evidence, $actor, 'reject unauthorized cancellation replay');
            self::fail('An unauthorized cancellation replay returned the result.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Order completion denied.', $error->getMessage());
        }
        $this->denyCompletion = false;
        self::assertSame(3, $orders->complete($order, 2, $evidence, $actor, 'replay committed cancellation'));
        self::assertSame(3, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)->count());
        self::assertSame(3, DB::table('commercial_order_history')->where('order_id', $order->value)->count());

        $conflictingEvidence = new CommercialOrderExecutionEvidence(
            'subscription.cancellation', $fingerprint, 'result:different-cancellation',
        );
        $this->expectExceptionMessage('Commercial order completion replay conflicts.');
        $orders->complete($order, 2, $conflictingEvidence, $actor, 'reject conflicting cancellation replay');
    }

    public function test_rejects_terminal_subscription_sources(): void
    {
        [$actor, $subscription] = $this->activeSubscription();
        $this->travelTo(new DateTimeImmutable('2028-12-31T00:00:00Z'));
        CommercialSubscriptionTestSupport::cancelAtTermEnd($this, $subscription, 2, $actor,
            'cancel source subscription');
        $changes = new CommercialSubscriptionChangeStore(new CommercialOrderStore($this));

        try {
            $changes->createDraft(new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Amendment, ['terms_reference' => 'new'],
                new DateTimeImmutable('2028-07-01T00:00:00+00:00'), null, 'subscription-change:terminal',
            ), $actor, 'reject terminal source amendment');
            self::fail('A terminal subscription accepted a change.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Terminal commercial subscription cannot be changed.', $exception->getMessage());
        }
    }

    public function test_upgrade_and_downgrade_drafts_require_an_active_published_product_in_the_same_family(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-07-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $changes = new CommercialSubscriptionChangeStore(new CommercialOrderStore($this));

        foreach ([
            ['product_reference' => 'product.missing', 'product_version' => 1],
            ['product_reference' => 'provider.plan', 'product_version' => 1],
            ['product_reference' => 'customer.inactive', 'product_version' => 1],
        ] as $index => $terms) {
            if ($index === 1) {
                $catalogue = new CommercialCatalogueDefinitionStore($this);
                $providerProduct = $catalogue->registerDraft(new CommercialCatalogueDefinition(
                    CommercialCatalogueRecordType::Product, 'provider.plan', 1, [
                        'family' => 'service_provider', 'module_references' => [], 'entitlement_references' => [],
                        'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                        'restriction_references' => [], 'override_references' => [],
                    ],
                ), $actor, 'register wrong-family change product');
                $catalogue->transitionVersion($providerProduct, 1, CommercialCatalogueVersionState::Published,
                    $actor, 'publish wrong-family change product');
                $id = DB::table('commercial_catalogues')->where('stable_reference', 'provider.plan')->value('id');
                self::assertIsString($id);
                $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($id),
                    CommercialCatalogueRecordState::Active, $actor, 'activate wrong-family change product');
            }
            if ($index === 2) {
                $catalogue = new CommercialCatalogueDefinitionStore($this);
                $inactiveProduct = $catalogue->registerDraft(new CommercialCatalogueDefinition(
                    CommercialCatalogueRecordType::Product, 'customer.inactive', 1, [
                        'family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                        'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                        'restriction_references' => [], 'override_references' => [],
                    ],
                ), $actor, 'register inactive change product');
                $catalogue->transitionVersion($inactiveProduct, 1, CommercialCatalogueVersionState::Published,
                    $actor, 'publish inactive change product');
                $id = DB::table('commercial_catalogues')->where('stable_reference', 'customer.inactive')->value('id');
                self::assertIsString($id);
                $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($id),
                    CommercialCatalogueRecordState::Active, $actor, 'activate change product before retirement');
                $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($id),
                    CommercialCatalogueRecordState::Inactive, $actor, 'retire change product');
            }

            foreach ([CommercialSubscriptionChangeType::Upgrade, CommercialSubscriptionChangeType::Downgrade] as $type) {
                try {
                    $effectiveAt = $type === CommercialSubscriptionChangeType::Upgrade
                        ? null : new DateTimeImmutable('2028-07-01T00:00:00+00:00');
                    $changes->createDraft(new CommercialSubscriptionChangeDefinition(
                        $subscription, $type, $terms, $effectiveAt, null,
                        'subscription-change:invalid-target:'.$index.':'.$type->value,
                        $this->replacementFor($subscription, $terms['product_reference'],
                            $terms['product_version'],
                            new DateTimeImmutable('2028-07-01T00:00:00+00:00')),
                        [],
                    ), $actor, 'reject unavailable target Product');
                    self::fail('A change order accepted an unavailable or wrong-family Product.');
                } catch (InvalidArgumentException $exception) {
                    self::assertSame('Commercial subscription change Product is unavailable.', $exception->getMessage());
                }
            }
        }

        self::assertSame(0, DB::table('commercial_orders')->whereIn('operation_reference', [
            'subscription.upgrade', 'subscription.downgrade',
        ])->count());
    }

    public function test_new_upgrade_draft_locks_its_active_target_product_against_concurrent_deactivation(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-07-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $changes = new CommercialSubscriptionChangeStore(new CommercialOrderStore($this));

        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $order = $changes->createDraft(new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Upgrade,
                ['product_reference' => 'customer.pro', 'product_version' => 2],
                null, null,
                'subscription-change:upgrade-lock',
                $this->replacementFor($subscription, 'customer.pro', 2,
                    new DateTimeImmutable('2028-07-01T00:00:00+00:00')),
                [],
            ), $actor, 'schedule upgrade with target catalogue lock');
            $queries = DB::getQueryLog();
        } finally {
            DB::disableQueryLog();
        }

        self::assertSame('draft', DB::table('commercial_orders')->where('id', $order->value)->value('state'));
        $targetProductLocks = array_filter($queries, static function (array $query): bool {
            $sql = strtolower($query['query']);

            return str_contains($sql, 'commercial_catalogues')
                && str_contains($sql, 'commercial_catalogue_versions')
                && str_contains($sql, 'for share')
                && in_array('customer.pro', $query['bindings'], true);
        });

        self::assertCount(1, $targetProductLocks,
            'A new change order must hold a shared lock on its exact active target Product/version.');
    }

    public function test_rejects_changed_source_terms_before_creating_a_change_order(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-07-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'accepted_terms' => json_encode(['price_reference' => 'unaccepted.price'], JSON_THROW_ON_ERROR),
        ]);
        $orders = new CommercialOrderStore($this);
        $changes = new CommercialSubscriptionChangeStore($orders);

        try {
            $changes->createDraft(new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Upgrade,
                ['product_reference' => 'customer.pro', 'product_version' => 2],
                null, null, 'subscription-change:tampered-terms',
                $this->replacementFor($subscription, 'customer.pro', 2,
                    new DateTimeImmutable('2028-07-01T00:00:00+00:00')),
                [],
            ), $actor, 'reject change from altered source terms');
            self::fail('A change order was created from altered subscription terms.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription accepted terms integrity check failed.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_orders')->where('operation_reference', 'subscription.upgrade')->count());
    }

    public function test_rejects_cancellation_before_the_current_term_end(): void
    {
        [$actor, $active] = $this->activeSubscription();
        $changes = new CommercialSubscriptionChangeStore(new CommercialOrderStore($this));
        try {
            $changes->createDraft(new CommercialSubscriptionChangeDefinition(
                $active, CommercialSubscriptionChangeType::Cancellation, ['reason_reference' => 'approved'],
                new DateTimeImmutable('2028-06-01T00:00:00+00:00'), null, 'subscription-change:early-cancel',
            ), $actor, 'reject early cancellation');
            self::fail('An early cancellation was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial cancellation cannot precede the current term end.', $exception->getMessage());
        }
    }

    public function test_downgrade_cannot_precede_the_next_billing_cycle(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00+00:00'));
        [$actor, $subscription] = $this->activeSubscription();
        $changes = new CommercialSubscriptionChangeStore(new CommercialOrderStore($this));
        try {
            $changes->createDraft(new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Downgrade,
                ['product_reference' => 'customer.pro', 'product_version' => 2],
                new DateTimeImmutable('2028-12-30T23:59:59+00:00'), null,
                'subscription-change:early-downgrade',
                $this->replacementFor($subscription, 'customer.pro', 2,
                    new DateTimeImmutable('2028-12-30T23:59:59+00:00')),
                [],
            ), $actor, 'reject downgrade before next billing cycle');
            self::fail('A base downgrade took effect before the next billing cycle.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial downgrade cannot precede the next billing cycle.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_orders')->where('operation_reference', 'subscription.downgrade')->count());

        $order = $changes->createDraft(new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Downgrade,
            ['product_reference' => 'customer.pro', 'product_version' => 2],
            new DateTimeImmutable('2028-12-31T00:00:00+00:00'), null,
            'subscription-change:next-cycle-downgrade',
            $this->replacementFor($subscription, 'customer.pro', 2,
                new DateTimeImmutable('2028-12-31T00:00:00+00:00')),
            [],
        ), $actor, 'schedule downgrade at next billing cycle');
        self::assertSame('subscription.downgrade', DB::table('commercial_orders')->where('id', $order->value)
            ->value('operation_reference'));
    }

    public function test_downgrade_completion_schedules_exact_replacement_and_activation_cuts_over_at_the_term_boundary(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $activationVerifier = new AcceptingCommercialSubscriptionActivationEvidenceVerifier;
        $orders = new CommercialOrderStore($this, activationVerifier: $activationVerifier);
        $changes = new CommercialSubscriptionChangeStore($orders);
        $cutoff = new DateTimeImmutable('2028-12-31T00:00:00Z');
        $replacement = $this->replacementFor($subscription, 'customer.pro', 2, $cutoff);
        $order = $changes->createDraft(new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Downgrade,
            ['product_reference' => 'customer.pro', 'product_version' => 2],
            $cutoff, null, 'subscription-change:execute-downgrade', $replacement,
            [],
        ), $actor, 'accept next-cycle downgrade');
        $orders->submit($order, 1, $actor, 'submit accepted downgrade');
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);

        $this->travelTo($cutoff);
        $orders->complete($order, 2, new CommercialOrderExecutionEvidence(
            'subscription.downgrade', $fingerprint, 'result:downgrade-scheduled',
        ), $actor, 'schedule accepted downgrade at term boundary');

        $replacementRow = DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $subscription->value)->first();
        self::assertNotNull($replacementRow);
        self::assertSame('customer.pro', $replacementRow->product_reference);
        self::assertEquals(2, $replacementRow->product_version);
        self::assertSame('pending_activation', $replacementRow->state);
        self::assertSame($replacement->termsFingerprint(), $replacementRow->accepted_terms_fingerprint);
        self::assertSame($subscription->value, $replacementRow->replaces_subscription_id);
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));

        self::assertIsString($replacementRow->id);
        $replacementId = CanonicalIdentifier::fromString($replacementRow->id);
        self::assertSame($replacementId->value, $orders->activateScheduledSubscriptionDowngrade(
            $order, 3, 'condition:accepted-downshift', 'evidence:accepted-downshift',
            $actor, 'activate evidence-verified downgrade replacement',
        )->value);
        self::assertSame($replacementId->value, $orders->activateScheduledSubscriptionDowngrade(
            $order, 3, 'condition:accepted-downshift', 'evidence:accepted-downshift',
            $actor, 'replay evidence-verified downgrade replacement',
        )->value);
        self::assertSame('expired', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $replacementId->value)->value('state'));
        self::assertSame('completed', $orders->snapshot($order)['state']);
        self::assertCount(1, $activationVerifier->bindings);
        $sourceCutover = DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->where('revision', 2)->first();
        self::assertNotNull($sourceCutover);
        self::assertIsString($sourceCutover->snapshot);
        $sourceSnapshot = json_decode($sourceCutover->snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($sourceSnapshot);
        self::assertSame('scheduled_replacement_cutover', $sourceSnapshot['event']);
        self::assertSame('downgrade', $sourceSnapshot['change_type']);
        self::assertSame($fingerprint, $sourceSnapshot['change_order_terms_fingerprint']);
    }

    public function test_downgrade_order_authority_denial_rolls_back_the_scheduled_replacement(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $orders = new CommercialOrderStore($this);
        $cutoff = new DateTimeImmutable('2028-12-31T00:00:00Z');
        $order = (new CommercialSubscriptionChangeStore($orders))->createDraft(
            new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Downgrade,
                ['product_reference' => 'customer.pro', 'product_version' => 2],
                $cutoff, null, 'subscription-change:denied-downgrade',
                $this->replacementFor($subscription, 'customer.pro', 2, $cutoff),
                [],
            ), $actor, 'schedule downgrade before authority check',
        );
        $orders->submit($order, 1, $actor, 'submit downgrade before authority check');
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);
        $this->travelTo($cutoff);
        $this->denyCompletion = true;

        try {
            $orders->complete($order, 2, new CommercialOrderExecutionEvidence(
                'subscription.downgrade', $fingerprint, 'result:denied-downgrade',
            ), $actor, 'deny downgrade completion');
            self::fail('Denied downgrade completion retained replacement state.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Order completion denied.', $exception->getMessage());
        }

        self::assertSame('pending', $orders->snapshot($order)['state']);
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame(0, DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $subscription->value)->count());
    }

    public function test_scheduled_downgrade_activation_fails_closed_without_cutting_off_the_source(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $orders = new CommercialOrderStore($this);
        $cutoff = new DateTimeImmutable('2028-12-31T00:00:00Z');
        $order = (new CommercialSubscriptionChangeStore($orders))->createDraft(
            new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Downgrade,
                ['product_reference' => 'customer.pro', 'product_version' => 2],
                $cutoff, null, 'subscription-change:fail-closed-downgrade-activation',
                $this->replacementFor($subscription, 'customer.pro', 2, $cutoff),
                [],
            ), $actor, 'create downgrade without production activation verifier',
        );
        $orders->submit($order, 1, $actor, 'submit downgrade without production activation verifier');
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);
        $this->travelTo($cutoff);
        $orders->complete($order, 2, new CommercialOrderExecutionEvidence(
            'subscription.downgrade', $fingerprint, 'result:fail-closed-downgrade-scheduled',
        ), $actor, 'schedule downgrade without production activation verifier');

        try {
            $orders->activateScheduledSubscriptionDowngrade($order, 3,
                'condition:accepted-downgrade', 'evidence:unverified-downgrade', $actor,
                'reject downgrade without verified activation');
            self::fail('Scheduled downgrade activated without authoritative evidence verification.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription activation evidence verification is unavailable.',
                $exception->getMessage());
        }

        self::assertSame('completed', $orders->snapshot($order)['state']);
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame('pending_activation', DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $subscription->value)->value('state'));
        self::assertSame(2, DB::table('commercial_subscription_history')
            ->where('subscription_id', $subscription->value)->count());
    }

    public function test_scheduled_subscription_change_can_be_withdrawn_before_effective_time_and_replayed(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $orders = new CommercialOrderStore($this);
        $changes = new CommercialSubscriptionChangeStore($orders);
        $order = $changes->createDraft(new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Downgrade,
            ['product_reference' => 'customer.pro', 'product_version' => 2],
            new DateTimeImmutable('2028-12-31T00:00:00Z'), null, 'subscription-change:withdraw-before-cutoff',
            $this->replacementFor($subscription, 'customer.pro', 2, new DateTimeImmutable('2028-12-31T00:00:00Z')),
            [],
        ), $actor, 'schedule downgrade eligible for withdrawal');
        $orders->submit($order, 1, $actor, 'submit scheduled downgrade');

        self::assertSame(3, $changes->withdrawBeforeEffectiveTime($order, 2, $actor,
            'withdraw scheduled downgrade before cutoff'));
        self::assertSame(3, $changes->withdrawBeforeEffectiveTime($order, 2, $actor,
            'replay scheduled downgrade withdrawal'));
        self::assertSame('cancelled', $orders->snapshot($order)['state']);
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame(3, DB::table('commercial_order_history')->where('order_id', $order->value)->count());
        self::assertSame(2, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)->count());
    }

    public function test_scheduled_subscription_change_cannot_be_withdrawn_at_or_after_effective_time(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $orders = new CommercialOrderStore($this);
        $changes = new CommercialSubscriptionChangeStore($orders);
        $effectiveAt = new DateTimeImmutable('2028-12-31T00:00:00Z');
        $order = $changes->createDraft(new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Downgrade,
            ['product_reference' => 'customer.pro', 'product_version' => 2],
            $effectiveAt, null, 'subscription-change:withdraw-at-cutoff',
            $this->replacementFor($subscription, 'customer.pro', 2, $effectiveAt),
            [],
        ), $actor, 'schedule downgrade with fixed cutoff');
        $orders->submit($order, 1, $actor, 'submit downgrade with fixed cutoff');
        $this->travelTo($effectiveAt);

        $this->expectExceptionMessage('Scheduled commercial change can only be withdrawn before its effective time.');
        $changes->withdrawBeforeEffectiveTime($order, 2, $actor, 'reject withdrawal at cutoff');
    }

    public function test_different_pending_changes_for_one_subscription_require_explicit_resolution(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription] = $this->activeSubscription();
        $orders = new CommercialOrderStore($this);
        $changes = new CommercialSubscriptionChangeStore($orders);
        $first = $changes->createDraft(new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Downgrade,
            ['product_reference' => 'customer.pro', 'product_version' => 2],
            new DateTimeImmutable('2028-12-31T00:00:00Z'), null, 'subscription-change:conflict-first',
            $this->replacementFor($subscription, 'customer.pro', 2,
                new DateTimeImmutable('2028-12-31T00:00:00Z')),
            [],
        ), $actor, 'schedule first subscription change');

        try {
            $changes->createDraft(new CommercialSubscriptionChangeDefinition(
                $subscription, CommercialSubscriptionChangeType::Cancellation,
                ['reason_reference' => 'accepted'],
                new DateTimeImmutable('2028-12-31T00:00:00Z'), null, 'subscription-change:conflict-second',
            ), $actor, 'reject conflicting subscription change');
            self::fail('A second pending change replaced or overlapped the first without resolution.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Another scheduled commercial change already exists.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('commercial_orders')->where('subject_reference', 'organization:customer-1')
            ->whereIn('operation_reference', ['subscription.downgrade', 'subscription.cancellation'])->count());

        $orders->cancel($first, 1, $actor, 'resolve the first scheduled change');
        $replacement = $changes->createDraft(new CommercialSubscriptionChangeDefinition(
            $subscription, CommercialSubscriptionChangeType::Cancellation,
            ['reason_reference' => 'accepted'],
            new DateTimeImmutable('2028-12-31T00:00:00Z'), null, 'subscription-change:after-resolution',
        ), $actor, 'schedule a change after explicit resolution');
        self::assertSame('subscription.cancellation', $orders->snapshot($replacement)['operation_reference']);
    }

    private function replacementFor(
        CanonicalIdentifier $currentSubscription,
        string $productReference,
        int $productVersion,
        DateTimeImmutable $effectiveAt,
    ): CommercialSubscriptionDefinition {
        $current = DB::table('commercial_subscriptions')->where('id', $currentSubscription->value)->first();
        self::assertNotNull($current);
        self::assertIsString($current->family);
        self::assertIsString($current->subject_reference);
        self::assertIsString($current->commercial_account_reference);

        return new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::from($current->family),
            $current->subject_reference,
            $current->commercial_account_reference,
            $productReference,
            $productVersion,
            ['price_reference' => 'accepted.price.pro.v2', 'policy_reference' => 'accepted.policy.v2'],
            $effectiveAt,
        );
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier} */
    private function activeSubscription(string $accountReference = 'commercial-account:customer-1',
        string $subjectReference = 'organization:customer-1', bool $allowFeatureAddon = false): array
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $version = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.base', 1,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [],
                'allowed_addon_types' => $allowFeatureAddon ? ['feature'] : [],
                'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register change test product');
        $catalogue->transitionVersion($version, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish change test product');
        $catalogueIdValue = DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.base')->value('id');
        self::assertIsString($catalogueIdValue);
        $catalogueId = CanonicalIdentifier::fromString($catalogueIdValue);
        $catalogue->transitionCatalogue($catalogueId, CommercialCatalogueRecordState::Active, $actor,
            'activate change test product');
        $targetVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.pro', 1,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register upgrade test Product');
        $catalogue->transitionVersion($targetVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish upgrade test Product');
        $targetId = DB::table('commercial_catalogues')->where('stable_reference', 'customer.pro')->value('id');
        self::assertIsString($targetId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($targetId),
            CommercialCatalogueRecordState::Active, $actor, 'activate upgrade test Product');
        $targetDraft = $catalogue->registerNextDraftVersion(CommercialCatalogueRecordType::Product,
            'customer.pro', ['family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => []],
            $actor, 'register next upgrade test Product version');
        $catalogue->transitionVersion($targetDraft, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish next upgrade test Product version');
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            $accountReference, 'main-portal:direct',
        ), $actor, 'register change test account');
        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $subscription = $subscriptions->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, $subjectReference, $accountReference, 'customer.base', 1,
            ['price_reference' => 'approved.price.v1', 'policy_reference' => 'approved.policy.v1'],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'), new DateTimeImmutable('2028-12-31T00:00:00+00:00'),
        ), $actor, 'create change test subscription');
        CommercialSubscriptionTestSupport::activate($subscriptions, $subscription, 1, $actor,
            'activate change test subscription');

        return [$actor, $subscription];
    }
}
