<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialAddonState;
use App\Application\Commercial\CommercialAddonType;
use App\Application\Commercial\CommercialCapacityReservation;
use App\Application\Commercial\CommercialCatalogueDefinition;
use App\Application\Commercial\CommercialCatalogueDefinitionStore;
use App\Application\Commercial\CommercialCatalogueRecordState;
use App\Application\Commercial\CommercialCatalogueRecordType;
use App\Application\Commercial\CommercialCatalogueVersionState;
use App\Application\Commercial\CommercialOrderExecutionEvidence;
use App\Application\Commercial\CommercialOrderStore;
use App\Application\Commercial\CommercialPurchasedAddonCancellationDefinition;
use App\Application\Commercial\CommercialPurchasedAddonChangeStore;
use App\Application\Commercial\CommercialPurchasedAddonDefinition;
use App\Application\Commercial\CommercialPurchasedAddonRenewalDefinition;
use App\Application\Commercial\CommercialPurchasedAddonStore;
use App\Application\Commercial\CommercialSubscriptionCapacityBindingStore;
use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use App\Application\Commercial\CommercialSubscriptionRenewalDefinition;
use App\Application\Commercial\CommercialSubscriptionState;
use App\Application\Execution\CapacityReservation;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\CommercialSubscriptionTestSupport;
use Tests\TestCase;

final class CommercialPurchasedAddonLifecycleTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    private ?string $deniedOperation = null;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Purchased add-on renewal denied.');
        }
    }

    public function test_persists_pending_addon_and_enforces_its_lifecycle(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $definition = $this->definition($subscription);
        $addon = $addons->createPending($definition, $actor, 'create accepted add-on terms');
        self::assertSame($addon->value, $addons->createPending($definition, $actor,
            'replay accepted add-on terms')->value);

        $addons->transition($addon, 1, CommercialAddonState::Active, $actor, 'activate eligible add-on');
        self::assertSame(2, $addons->transition($addon, 1, CommercialAddonState::Active,
            $actor, 'activate eligible add-on'));
        self::assertSame(3, $addons->transition($addon, 2, CommercialAddonState::Suspended,
            $actor, 'restrict add-on'));
        self::assertSame(4, $addons->transition($addon, 3, CommercialAddonState::Active,
            $actor, 'restore add-on'));
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        self::assertSame(5, $addons->transition($addon, 4, CommercialAddonState::Cancelled,
            $actor, 'cancel add-on at governed boundary'));

        $row = DB::table('commercial_purchased_addons')->where('id', $addon->value)->first();
        self::assertNotNull($row);
        self::assertSame('cancelled', $row->state);
        self::assertEquals(5, $row->revision);
        self::assertSame(5, DB::table('commercial_purchased_addon_history')->where('addon_id', $addon->value)->count());
        self::assertSame('cancelled', $addons->snapshot($addon)['state']);

        $this->deniedOperation = 'commercial_purchased_addons.create';
        try {
            $addons->createPending($definition, $actor, 'deny current add-on replay');
            self::fail('A current-authority denial did not reject an add-on creation replay.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on renewal denied.', $exception->getMessage());
        }

        try {
            $addons->snapshot(CanonicalIdentifier::generate());
            self::fail('A missing purchased add-on snapshot was returned.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on is unavailable.', $exception->getMessage());
        }
    }

    public function test_addon_creation_rejects_malformed_utf8_and_control_bytes_in_audit_reasons(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $definition = $this->definition($subscription);
        $before = DB::table('commercial_purchased_addons')->count();

        foreach (["malformed\xC3\x28", "control\x1Fbyte", "delete\x7Fbyte"] as $reason) {
            try {
                $addons->createPending($definition, $actor, $reason);
                self::fail('A malformed audit reason was accepted for Add-on creation.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Purchased add-on reason is unavailable.', $exception->getMessage());
            }
        }

        self::assertSame($before, DB::table('commercial_purchased_addons')->count());
    }

    public function test_active_addon_cannot_cancel_before_its_accepted_term_ends(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor,
            'create add-on with a future cancellation boundary');
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
            'activate add-on with a future cancellation boundary');

        try {
            $addons->transition($addon, 2, CommercialAddonState::Cancelled, $actor,
                'reject cancellation before accepted term end');
            self::fail('An active Add-on was cancelled before its accepted term ended.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on cancellation is unavailable before term end.',
                $exception->getMessage());
        }
        self::assertSame('active', $addons->snapshot($addon)['state']);
        self::assertSame(2, $addons->snapshot($addon)['revision']);
        self::assertSame(2, DB::table('commercial_purchased_addon_history')->where('addon_id', $addon->value)->count());
    }

    public function test_feature_addon_rejects_an_overlapping_boolean_grant_from_another_addon(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addons->createPending($this->definition($subscription), $actor, 'create first boolean add-on grant');

        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $version = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, 'addon.feature.analytics-alternate', 1,
            ['addon_type' => 'feature', 'eligible_families' => ['customer'],
                'compatible_products' => [['product_reference' => 'customer.base.addon-test', 'product_version' => 1]],
                'entitlement_bindings' => [['entitlement_reference' => 'feature.addon-test', 'entitlement_version' => 1]],
                'capacity_bindings' => [], 'independent_service_eligible' => false],
        ), $actor, 'register alternate add-on with duplicate boolean entitlement');
        $catalogue->transitionVersion($version, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish alternate add-on with duplicate boolean entitlement');
        $id = DB::table('commercial_catalogues')->where('stable_reference', 'addon.feature.analytics-alternate')->value('id');
        self::assertIsString($id);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($id), CommercialCatalogueRecordState::Active,
            $actor, 'activate alternate add-on');

        $definition = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:addon-test', 'commercial-account:addon-test',
            'addon.feature.analytics-alternate', 1, 'addon:purchase:alternate-boolean', $subscription, null,
            ['terms_reference' => 'approved.addon.terms.v1'],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'), new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );

        try {
            $addons->createPending($definition, $actor, 'reject overlapping boolean grant');
            self::fail('An overlapping duplicate Boolean entitlement grant was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on duplicates an overlapping Boolean entitlement grant.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('commercial_purchased_addons')->count());
    }

    public function test_feature_addon_rejects_a_boolean_entitlement_already_in_its_base_product(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures(productIncludesAddonEntitlement: true);

        try {
            $addons->createPending($this->definition($subscription), $actor,
                'reject feature already included in base product');
            self::fail('An add-on duplicating a Boolean entitlement included in its base Product was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on duplicates a Boolean entitlement included in its base Product.',
                $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_purchased_addons')->count());
    }

    public function test_nonstackable_addon_rejects_a_second_overlapping_purchase(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addons->createPending($this->definition($subscription), $actor,
            'create nonstackable Add-on purchase');
        $second = $this->withIdempotencyKey($this->definition($subscription), 'addon:purchase:nonstackable-second');

        try {
            $addons->createPending($second, $actor, 'reject overlapping nonstackable Add-on purchase');
            self::fail('A second overlapping purchase of a nonstackable Add-on was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on catalogue definition does not permit stacking.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('commercial_purchased_addons')->count());
    }

    public function test_capacity_addon_purchase_pins_contribution_and_later_catalogue_version_cannot_rewrite_it(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures(capacityAddon: true);
        $definition = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Capacity,
            'organization:addon-test',
            'commercial-account:addon-test',
            'addon.capacity.users',
            1,
            'addon:purchase:capacity-snapshot',
            $subscription,
            null,
            ['terms_reference' => 'approved.capacity.terms.v1', 'quantity' => 2],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );

        $purchased = $addons->createPending($definition, $actor, 'accept versioned capacity terms');
        $row = DB::table('commercial_purchased_addons')->where('id', $purchased->value)->first();
        self::assertNotNull($row);
        self::assertIsString($row->accepted_terms);
        self::assertIsString($row->accepted_terms_fingerprint);
        $accepted = json_decode($row->accepted_terms, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($accepted);
        self::assertSame(2, $accepted['quantity']);
        self::assertSame([[
            'capacity_reference' => 'capacity.addon-test',
            'capacity_version' => 1,
            'measurement_unit' => 'user',
            'composition' => 'additive',
            'per_unit_contribution' => 3,
        ]], $accepted['capacity_contributions']);
        self::assertSame(hash('sha256', $row->accepted_terms), $row->accepted_terms_fingerprint);

        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $nextVersion = $catalogue->registerNextDraftVersion(
            CommercialCatalogueRecordType::AddonType,
            'addon.capacity.users',
            [
                'addon_type' => 'capacity',
                'eligible_families' => ['customer'],
                'compatible_products' => [['product_reference' => 'customer.base.addon-test', 'product_version' => 1]],
                'entitlement_bindings' => [],
                'capacity_bindings' => [['capacity_reference' => 'capacity.addon-test', 'capacity_version' => 1]],
                'capacity_contributions' => [[
                    'capacity_reference' => 'capacity.addon-test', 'capacity_version' => 1,
                    'measurement_unit' => 'user', 'composition' => 'additive', 'per_unit_contribution' => 99,
                ]],
                'independent_service_eligible' => false,
                'minimum_quantity' => 1,
                'maximum_quantity' => 4,
                'stackable' => true,
            ],
            $actor,
            'register new capacity Add-on version',
        );
        $catalogue->transitionVersion($nextVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish new capacity Add-on version');

        $rowAfterPublication = DB::table('commercial_purchased_addons')->where('id', $purchased->value)->first();
        self::assertNotNull($rowAfterPublication);
        self::assertIsString($rowAfterPublication->accepted_terms);
        self::assertIsString($rowAfterPublication->accepted_terms_fingerprint);
        self::assertSame($row->accepted_terms, $rowAfterPublication->accepted_terms);
        self::assertSame($row->accepted_terms_fingerprint, $rowAfterPublication->accepted_terms_fingerprint);
        self::assertSame(1, filter_var($rowAfterPublication->addon_version, FILTER_VALIDATE_INT));

        $addons->transition($purchased, 1, CommercialAddonState::Active, $actor,
            'activate accepted capacity Add-on terms');
        DB::table('capacity_pools')->insert([
            'pool_key' => 'users.addon-test.pool', 'limit_value' => 1, 'version' => 1,
        ]);
        $existingAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $existingAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:existing-addon-capacity',
            'request_key' => $existingAttempt->value,
            'fingerprint' => hash('sha256', $existingAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        DB::table('capacity_allocations')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'pool_key' => 'users.addon-test.pool',
            'subject_key' => 'organization:existing-addon-capacity',
            'attempt_id' => $existingAttempt->value,
            'state' => 'consumed',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
        ]);
        $existingSubjectAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $existingSubjectAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test',
            'request_key' => $existingSubjectAttempt->value,
            'fingerprint' => hash('sha256', $existingSubjectAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        DB::table('capacity_allocations')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'pool_key' => 'users.addon-test.pool',
            'subject_key' => 'organization:addon-test',
            'attempt_id' => $existingSubjectAttempt->value,
            'state' => 'consumed',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
        ]);
        $attempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $attempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test',
            'request_key' => $attempt->value,
            'fingerprint' => hash('sha256', $attempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        $reservation = new CommercialCapacityReservation(new CapacityReservation);

        $allocation = $reservation->reserve(
            $subscription, 'capacity.addon-test', 'organization:addon-test', $attempt->value, 60,
        );

        self::assertSame('reserved', DB::table('capacity_allocations')->where('id', $allocation)->value('state'));
        self::assertSame(2, DB::table('capacity_allocations')->where('pool_key', 'users.addon-test.pool')
            ->where('subject_key', 'organization:addon-test')
            ->whereIn('state', ['reserved', 'consumed', 'uncertain'])->count());

        $outOfBoundsTerms = $accepted;
        $outOfBoundsTerms['quantity'] = 5;
        $outOfBoundsEncoded = json_encode($outOfBoundsTerms, JSON_THROW_ON_ERROR);
        DB::table('commercial_purchased_addons')->where('id', $purchased->value)->update([
            'accepted_terms' => $outOfBoundsEncoded,
            'accepted_terms_fingerprint' => hash('sha256', $outOfBoundsEncoded),
        ]);
        $rejectedAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $rejectedAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test',
            'request_key' => $rejectedAttempt->value,
            'fingerprint' => hash('sha256', $rejectedAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        try {
            $reservation->reserve(
                $subscription, 'capacity.addon-test', 'organization:addon-test', $rejectedAttempt->value, 60,
            );
            self::fail('A purchased Capacity Add-on quantity outside its published maximum was consumed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased Add-on quantity is outside its published bounds.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $rejectedAttempt->value)->count());

        $alteredTerms = $accepted;
        $alteredTerms['capacity_contributions'][] = [
            'capacity_reference' => 'capacity.unpublished-extra',
            'capacity_version' => 1,
            'measurement_unit' => 'user',
            'composition' => 'additive',
            'per_unit_contribution' => 100,
        ];
        $alteredEncoded = json_encode($alteredTerms, JSON_THROW_ON_ERROR);
        DB::table('commercial_purchased_addons')->where('id', $purchased->value)->update([
            'accepted_terms' => $alteredEncoded,
            'accepted_terms_fingerprint' => hash('sha256', $alteredEncoded),
        ]);
        $alteredAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $alteredAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test',
            'request_key' => $alteredAttempt->value,
            'fingerprint' => hash('sha256', $alteredAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        try {
            $reservation->reserve(
                $subscription, 'capacity.addon-test', 'organization:addon-test', $alteredAttempt->value, 60,
            );
            self::fail('Capacity terms with an extra contribution outside the published version were accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased Add-on capacity terms do not match their published version.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $alteredAttempt->value)->count());
    }

    public function test_new_capacity_addon_purchase_rejects_unpublished_contribution_terms(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures(capacityAddon: true);
        $catalogueId = DB::table('commercial_catalogues')->where('stable_reference', 'addon.capacity.users')
            ->value('id');
        self::assertIsString($catalogueId);
        $encoded = DB::table('commercial_catalogue_versions')->where('catalogue_id', $catalogueId)
            ->where('version', 1)->value('definition');
        self::assertIsString($encoded);
        $published = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($published);
        unset($published['capacity_contributions']);
        DB::table('commercial_catalogue_versions')->where('catalogue_id', $catalogueId)->where('version', 1)
            ->update(['definition' => json_encode($published, JSON_THROW_ON_ERROR)]);

        $legacyDefinition = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Capacity, 'organization:addon-test', 'commercial-account:addon-test',
            'addon.capacity.users', 1, 'addon:purchase:legacy-capacity-replay', $subscription, null,
            ['terms_reference' => 'legacy.capacity.terms.v1', 'quantity' => 1],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );
        $legacyPurchase = $addons->createPending($legacyDefinition, $actor, 'preserve historical capacity terms');
        self::assertSame($legacyPurchase->value,
            $addons->createPending($legacyDefinition, $actor, 'replay historical capacity terms')->value);

        $definition = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Capacity, 'organization:addon-test', 'commercial-account:addon-test',
            'addon.capacity.users', 1, 'addon:purchase:unpublished-contribution', $subscription, null,
            ['terms_reference' => 'legacy.capacity.terms.v1', 'quantity' => 1,
                'capacity_contributions' => [[
                    'capacity_reference' => 'capacity.addon-test', 'capacity_version' => 1,
                    'measurement_unit' => 'user', 'composition' => 'additive', 'per_unit_contribution' => 99,
                ]]],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );

        try {
            $addons->createPending($definition, $actor, 'reject an unpublished capacity contribution');
            self::fail('A new purchased Add-on accepted a capacity contribution absent from its published version.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Accepted Add-on capacity terms have no published contribution.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('commercial_purchased_addons')->count());
    }

    public function test_stacked_capacity_addon_purchases_compose_into_effective_reservation_limit(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures(capacityAddon: true);
        $purchases = [];
        foreach ([1, 2] as $index => $quantity) {
            $purchase = $addons->createPending(new CommercialPurchasedAddonDefinition(
                CommercialAddonType::Capacity,
                'organization:addon-test',
                'commercial-account:addon-test',
                'addon.capacity.users',
                1,
                'addon:capacity:stacked-reservation:'.$index,
                $subscription,
                null,
                ['terms_reference' => 'approved.capacity.terms.v1', 'quantity' => $quantity],
                new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
            ), $actor, 'accept separately purchased Capacity Add-on quantity');
            $addons->transition($purchase, 1, CommercialAddonState::Active, $actor,
                'activate separately purchased Capacity Add-on quantity');
            $purchases[] = $purchase;
        }

        self::assertCount(2, $purchases);
        DB::table('capacity_pools')->insert([
            'pool_key' => 'users.addon-test.pool', 'limit_value' => 1, 'version' => 1,
        ]);
        $reservations = new CommercialCapacityReservation(new CapacityReservation);
        foreach (range(1, 10) as $index) {
            $attempt = CanonicalIdentifier::generate();
            DB::table('execution_attempts')->insert([
                'id' => $attempt->value,
                'owner' => 'Commercial',
                'operation' => 'commercial.capacity.reserve',
                'context_key' => 'organization:addon-test',
                'request_key' => $attempt->value,
                'fingerprint' => hash('sha256', $attempt->value),
                'request_binding' => null,
                'status' => 'pending',
                'created_at' => now(),
            ]);
            $reservations->reserve(
                $subscription, 'capacity.addon-test', 'organization:addon-test', $attempt->value, 60,
            );
        }

        $rejectedAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $rejectedAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test',
            'request_key' => $rejectedAttempt->value,
            'fingerprint' => hash('sha256', $rejectedAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        try {
            $reservations->reserve(
                $subscription, 'capacity.addon-test', 'organization:addon-test', $rejectedAttempt->value, 60,
            );
            self::fail('Reservation exceeded the base limit plus both accepted stacked Add-on contributions.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Capacity unavailable.', $exception->getMessage());
        }
        self::assertSame(10, DB::table('capacity_allocations')->where('pool_key', 'users.addon-test.pool')
            ->where('subject_key', 'organization:addon-test')->whereIn('state', ['reserved', 'consumed', 'uncertain'])
            ->count());
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $rejectedAttempt->value)->count());
    }

    public function test_capacity_addon_cancellation_preserves_capacity_until_accepted_term_end(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures(capacityAddon: true);
        $addon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Capacity,
            'organization:addon-test',
            'commercial-account:addon-test',
            'addon.capacity.users',
            1,
            'addon:capacity:cancellation:term-end',
            $subscription,
            null,
            ['terms_reference' => 'approved.capacity.terms.v1', 'quantity' => 2],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        ), $actor, 'create capacity Add-on for end-of-term cancellation');
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
            'activate capacity Add-on before scheduled cancellation');
        DB::table('capacity_pools')->insert([
            'pool_key' => 'users.addon-test.pool', 'limit_value' => 1, 'version' => 1,
        ]);

        $reservations = new CommercialCapacityReservation(new CapacityReservation);
        $existingAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $existingAttempt->value, 'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve', 'context_key' => 'organization:existing-addon-capacity',
            'request_key' => $existingAttempt->value, 'fingerprint' => hash('sha256', $existingAttempt->value),
            'request_binding' => null, 'status' => 'pending', 'created_at' => now(),
        ]);
        DB::table('capacity_allocations')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'pool_key' => 'users.addon-test.pool',
            'subject_key' => 'organization:existing-addon-capacity',
            'attempt_id' => $existingAttempt->value,
            'state' => 'consumed',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
        ]);

        $orders = new CommercialOrderStore($this);
        $changes = new CommercialPurchasedAddonChangeStore($orders, $addons);
        $order = $changes->createCancellationDraft(new CommercialPurchasedAddonCancellationDefinition(
            $addon, 2, 'addon:capacity:cancellation:term-end-order',
        ), $actor, 'schedule capacity reduction at accepted term end');
        $scheduled = $orders->snapshot($order);
        self::assertIsString($scheduled['effective_at']);
        self::assertSame('2029-01-01T00:00:00+00:00', (new DateTimeImmutable($scheduled['effective_at']))->format(DATE_ATOM));
        self::assertSame(CommercialAddonState::Active->value, $addons->snapshot($addon)['state']);

        $nextAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $nextAttempt->value, 'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve', 'context_key' => 'organization:addon-test',
            'request_key' => $nextAttempt->value, 'fingerprint' => hash('sha256', $nextAttempt->value),
            'request_binding' => null, 'status' => 'pending', 'created_at' => now(),
        ]);

        $nextAllocation = $reservations->reserve(
            $subscription, 'capacity.addon-test', 'organization:addon-test', $nextAttempt->value, 60,
        );
        $reservations->convert(
            $subscription, 'capacity.addon-test', 'organization:addon-test', $nextAllocation, $nextAttempt->value,
        );

        self::assertNotSame('', $nextAllocation);
        self::assertSame(2, DB::table('capacity_allocations')->where('pool_key', 'users.addon-test.pool')
            ->whereIn('state', ['reserved', 'consumed', 'uncertain'])->count());
        self::assertSame(CommercialAddonState::Active->value, $addons->snapshot($addon)['state']);

        $orders->submit($order, 1, $actor, 'submit capacity Add-on cancellation');
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);
        $evidence = new CommercialOrderExecutionEvidence('purchased_addon.cancellation', $fingerprint,
            'result:capacity-addon-cancellation');
        self::assertSame(3, $orders->complete($order, 2, $evidence, $actor,
            'apply capacity Add-on cancellation at accepted term end'));
        self::assertSame(CommercialAddonState::Cancelled->value, $addons->snapshot($addon)['state']);
        self::assertSame(2, DB::table('capacity_allocations')->where('pool_key', 'users.addon-test.pool')
            ->whereIn('state', ['reserved', 'consumed', 'uncertain'])->count());

        $afterCutoffAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $afterCutoffAttempt->value, 'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve', 'context_key' => 'organization:addon-test',
            'request_key' => $afterCutoffAttempt->value,
            'fingerprint' => hash('sha256', $afterCutoffAttempt->value),
            'request_binding' => null, 'status' => 'pending', 'created_at' => now(),
        ]);
        try {
            $reservations->reserve(
                $subscription, 'capacity.addon-test', 'organization:addon-test', $afterCutoffAttempt->value, 60,
            );
            self::fail('A new reservation used capacity from a cancelled Add-on after its accepted cutoff.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Capacity unavailable.', $exception->getMessage());
        }
        self::assertSame(2, DB::table('capacity_allocations')->where('pool_key', 'users.addon-test.pool')
            ->whereIn('state', ['reserved', 'consumed', 'uncertain'])->count());
    }

    public function test_suspended_capacity_addon_stops_contributing_without_removing_existing_reservation(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures(capacityAddon: true);
        $addon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Capacity,
            'organization:addon-test',
            'commercial-account:addon-test',
            'addon.capacity.users',
            1,
            'addon:capacity:suspended-reservation',
            $subscription,
            null,
            ['terms_reference' => 'approved.capacity.terms.v1', 'quantity' => 2],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        ), $actor, 'create Capacity Add-on for suspension check');
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
            'activate Capacity Add-on for suspension check');
        DB::table('capacity_pools')->insert([
            'pool_key' => 'users.addon-test.pool', 'limit_value' => 1, 'version' => 1,
        ]);

        $reservations = new CommercialCapacityReservation(new CapacityReservation);
        $existingAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $existingAttempt->value, 'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve', 'context_key' => 'organization:existing-capacity-user',
            'request_key' => $existingAttempt->value, 'fingerprint' => hash('sha256', $existingAttempt->value),
            'request_binding' => null, 'status' => 'pending', 'created_at' => now(),
        ]);
        DB::table('capacity_allocations')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'pool_key' => 'users.addon-test.pool', 'subject_key' => 'organization:existing-capacity-user',
            'attempt_id' => $existingAttempt->value, 'state' => 'consumed',
            'expires_at' => now()->addDay(), 'created_at' => now(),
        ]);
        $firstAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $firstAttempt->value, 'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve', 'context_key' => 'organization:addon-test',
            'request_key' => $firstAttempt->value, 'fingerprint' => hash('sha256', $firstAttempt->value),
            'request_binding' => null, 'status' => 'pending', 'created_at' => now(),
        ]);
        $allocation = $reservations->reserve(
            $subscription, 'capacity.addon-test', 'organization:addon-test', $firstAttempt->value, 60,
        );
        $reservations->convert(
            $subscription, 'capacity.addon-test', 'organization:addon-test', $allocation, $firstAttempt->value,
        );
        self::assertSame('consumed', DB::table('capacity_allocations')->where('id', $allocation)->value('state'));

        $addons->transition($addon, 2, CommercialAddonState::Suspended, $actor,
            'suspend Capacity Add-on');
        $secondAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $secondAttempt->value, 'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve', 'context_key' => 'organization:addon-test',
            'request_key' => $secondAttempt->value, 'fingerprint' => hash('sha256', $secondAttempt->value),
            'request_binding' => null, 'status' => 'pending', 'created_at' => now(),
        ]);
        try {
            $reservations->reserve(
                $subscription, 'capacity.addon-test', 'organization:addon-test', $secondAttempt->value, 60,
            );
            self::fail('A suspended Capacity Add-on continued contributing to new reservations.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Capacity unavailable.', $exception->getMessage());
        }
        self::assertSame('consumed', DB::table('capacity_allocations')->where('id', $allocation)->value('state'));
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $secondAttempt->value)->count());
        self::assertSame(2, DB::table('capacity_allocations')->where('pool_key', 'users.addon-test.pool')
            ->whereIn('state', ['reserved', 'consumed', 'uncertain'])->count());

        $addons->transition($addon, 3, CommercialAddonState::Active, $actor,
            'restore Capacity Add-on within its accepted term');
        $restoredAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $restoredAttempt->value, 'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve', 'context_key' => 'organization:addon-test',
            'request_key' => $restoredAttempt->value, 'fingerprint' => hash('sha256', $restoredAttempt->value),
            'request_binding' => null, 'status' => 'pending', 'created_at' => now(),
        ]);
        $restoredAllocation = $reservations->reserve(
            $subscription, 'capacity.addon-test', 'organization:addon-test', $restoredAttempt->value, 60,
        );
        self::assertSame('active', $addons->snapshot($addon)['state']);
        self::assertSame('reserved', DB::table('capacity_allocations')->where('id', $restoredAllocation)->value('state'));
        self::assertSame('consumed', DB::table('capacity_allocations')->where('id', $allocation)->value('state'));
    }

    public function test_capacity_addon_contribution_applies_only_during_accepted_validity(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures(capacityAddon: true);
        $addon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Capacity,
            'organization:addon-test',
            'commercial-account:addon-test',
            'addon.capacity.users',
            1,
            'addon:capacity:future-validity',
            $subscription,
            null,
            ['terms_reference' => 'approved.capacity.terms.v1', 'quantity' => 2],
            new DateTimeImmutable('2028-07-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        ), $actor, 'accept future capacity Add-on term');
        DB::table('capacity_pools')->insert([
            'pool_key' => 'users.addon-test.pool', 'limit_value' => 1, 'version' => 1,
        ]);

        $existingAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $existingAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:existing-future-capacity',
            'request_key' => $existingAttempt->value,
            'fingerprint' => hash('sha256', $existingAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        DB::table('capacity_allocations')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'pool_key' => 'users.addon-test.pool',
            'subject_key' => 'organization:existing-future-capacity',
            'attempt_id' => $existingAttempt->value,
            'state' => 'consumed',
            'expires_at' => now()->addDay(),
            'created_at' => now(),
        ]);

        $reservations = new CommercialCapacityReservation(new CapacityReservation);
        $beforeStartAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $beforeStartAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test',
            'request_key' => $beforeStartAttempt->value,
            'fingerprint' => hash('sha256', $beforeStartAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        try {
            $reservations->reserve(
                $subscription, 'capacity.addon-test', 'organization:addon-test', $beforeStartAttempt->value, 60,
            );
            self::fail('A future Capacity Add-on contributed before its accepted effective start.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Capacity unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $beforeStartAttempt->value)->count());

        $this->travelTo(new DateTimeImmutable('2028-07-01T00:00:00Z'));
        self::assertSame(2, $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
            'activate Capacity Add-on at accepted effective start'));
        $atStartAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $atStartAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test',
            'request_key' => $atStartAttempt->value,
            'fingerprint' => hash('sha256', $atStartAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        $allocation = $reservations->reserve(
            $subscription, 'capacity.addon-test', 'organization:addon-test', $atStartAttempt->value, 60,
        );

        self::assertNotSame('', $allocation);
        self::assertSame('reserved', DB::table('capacity_allocations')->where('id', $allocation)->value('state'));

        // The contribution ends at the accepted cutoff even if the lifecycle
        // worker has not yet moved the Add-on out of Active.
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        $atEndAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $atEndAttempt->value,
            'owner' => 'Commercial',
            'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test',
            'request_key' => $atEndAttempt->value,
            'fingerprint' => hash('sha256', $atEndAttempt->value),
            'request_binding' => null,
            'status' => 'pending',
            'created_at' => now(),
        ]);
        try {
            $reservations->reserve(
                $subscription, 'capacity.addon-test', 'organization:addon-test', $atEndAttempt->value, 60,
            );
            self::fail('An Add-on contributed at its accepted effective end.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Capacity unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $atEndAttempt->value)->count());
    }

    public function test_stackable_addon_enforces_aggregate_quantity_across_overlapping_purchases(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures(
            addonMinimumQuantity: 2, addonMaximumQuantity: 5, addonStackable: true);
        foreach ([1, 6] as $invalidQuantity) {
            $invalid = $this->withQuantity($this->withIdempotencyKey($this->definition($subscription),
                'addon:purchase:invalid-quantity:'.$invalidQuantity), $invalidQuantity);
            try {
                $addons->createPending($invalid, $actor, 'reject Add-on quantity outside catalogue bounds');
                self::fail('An Add-on quantity outside its catalogue bounds was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Purchased add-on quantity is outside its accepted catalogue bounds.',
                    $exception->getMessage());
            }
        }
        $first = $this->withQuantity($this->definition($subscription), 3);
        $addons->createPending($first, $actor, 'create first stackable Add-on quantity');
        $second = $this->withQuantity($this->withIdempotencyKey($this->definition($subscription),
            'addon:purchase:stackable-second'), 2);
        $addons->createPending($second, $actor, 'create second stackable Add-on quantity');

        $third = $this->withQuantity($this->withIdempotencyKey($this->definition($subscription),
            'addon:purchase:stackable-third'), 1);
        try {
            $addons->createPending($third, $actor, 'reject quantity above stackable Add-on maximum');
            self::fail('Stackable purchases exceeded the catalogue maximum quantity.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Stacked purchased add-on quantity exceeds its catalogue maximum.', $exception->getMessage());
        }

        self::assertSame(2, DB::table('commercial_purchased_addons')->count());
        $quantities = DB::table('commercial_purchased_addons')->get(['accepted_terms'])
            ->map(static function (object $row): int {
                if (! is_string($row->accepted_terms)) {
                    throw new InvalidArgumentException('Purchased add-on fixture terms are unavailable.');
                }
                $terms = json_decode($row->accepted_terms, true);
                if (! is_array($terms) || ! is_int($terms['quantity'] ?? null)) {
                    throw new InvalidArgumentException('Purchased add-on fixture quantity is unavailable.');
                }

                return $terms['quantity'];
            })->all();
        sort($quantities);
        self::assertSame([2, 3], $quantities);
    }

    public function test_addon_cancellation_is_scheduled_at_term_end_and_commits_atomically(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor,
            'create Add-on for scheduled cancellation');
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
            'activate Add-on for scheduled cancellation');

        $orders = new CommercialOrderStore($this);
        $changes = new CommercialPurchasedAddonChangeStore($orders, $addons);
        $definition = new CommercialPurchasedAddonCancellationDefinition($addon, 2,
            'addon:cancellation:term-end');
        $order = $changes->createCancellationDraft($definition, $actor, 'schedule Add-on cancellation at term end');
        self::assertSame($order->value, $changes->createCancellationDraft($definition, $actor,
            'replay scheduled Add-on cancellation')->value);
        self::assertSame('draft', $orders->snapshot($order)['state']);
        $effectiveAt = $orders->snapshot($order)['effective_at'];
        self::assertIsString($effectiveAt);
        self::assertSame('2029-01-01T00:00:00+00:00', (new DateTimeImmutable($effectiveAt))->format(DATE_ATOM));
        self::assertSame('active', $addons->snapshot($addon)['state']);

        try {
            $changes->createCancellationDraft(new CommercialPurchasedAddonCancellationDefinition($addon, 2,
                'addon:cancellation:conflict'), $actor, 'reject duplicate Add-on cancellation schedule');
            self::fail('A second scheduled cancellation was accepted for the same Purchased Add-on.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Another scheduled Purchased Add-on change already exists.', $exception->getMessage());
        }
        $orders->submit($order, 1, $actor, 'submit scheduled Add-on cancellation');

        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        $fingerprint = $orders->snapshot($order)['accepted_terms_fingerprint'];
        self::assertIsString($fingerprint);
        $evidence = new CommercialOrderExecutionEvidence('purchased_addon.cancellation', $fingerprint,
            'result:addon-cancellation');
        $this->deniedOperation = 'commercial_orders.transition';
        try {
            $orders->complete($order, 2, $evidence, $actor, 'deny scheduled Add-on cancellation');
            self::fail('Scheduled Add-on cancellation bypassed Order authority.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on renewal denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame('active', $addons->snapshot($addon)['state']);
        self::assertSame('pending', $orders->snapshot($order)['state']);
        self::assertSame(2, DB::table('commercial_purchased_addon_history')->where('addon_id', $addon->value)->count());

        self::assertSame(3, $orders->complete($order, 2, $evidence, $actor, 'execute scheduled Add-on cancellation'));
        self::assertSame('cancelled', $addons->snapshot($addon)['state']);
        self::assertSame('completed', $orders->snapshot($order)['state']);
        self::assertSame($order->value, $changes->createCancellationDraft($definition, $actor,
            'replay completed Add-on cancellation request')->value);
        self::assertSame(3, DB::table('commercial_purchased_addon_history')->where('addon_id', $addon->value)->count());
        self::assertSame(3, DB::table('commercial_order_history')->where('order_id', $order->value)->count());
    }

    public function test_scheduled_addon_cancellation_can_be_withdrawn_only_before_its_cutoff(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor,
            'create Add-on for cancellation withdrawal');
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
            'activate Add-on for cancellation withdrawal');
        $orders = new CommercialOrderStore($this);
        $changes = new CommercialPurchasedAddonChangeStore($orders, $addons);
        $order = $changes->createCancellationDraft(new CommercialPurchasedAddonCancellationDefinition(
            $addon, 2, 'addon:cancellation:withdraw-before-cutoff'), $actor,
            'schedule Add-on cancellation to withdraw');
        $orders->submit($order, 1, $actor, 'submit Add-on cancellation to withdraw');

        self::assertSame(3, $changes->withdrawBeforeEffectiveTime($order, 2, $actor,
            'withdraw scheduled Add-on cancellation'));
        self::assertSame(3, $changes->withdrawBeforeEffectiveTime($order, 2, $actor,
            'replay Add-on cancellation withdrawal'));
        self::assertSame('cancelled', $orders->snapshot($order)['state']);
        self::assertSame('active', $addons->snapshot($addon)['state']);
        self::assertSame(2, DB::table('commercial_purchased_addon_history')->where('addon_id', $addon->value)->count());
    }

    public function test_scheduled_addon_cancellation_cannot_be_withdrawn_at_its_cutoff(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor,
            'create Add-on for cutoff withdrawal guard');
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
            'activate Add-on for cutoff withdrawal guard');
        $orders = new CommercialOrderStore($this);
        $changes = new CommercialPurchasedAddonChangeStore($orders, $addons);
        $order = $changes->createCancellationDraft(new CommercialPurchasedAddonCancellationDefinition(
            $addon, 2, 'addon:cancellation:withdraw-at-cutoff'), $actor,
            'schedule Add-on cancellation for cutoff guard');
        $orders->submit($order, 1, $actor, 'submit Add-on cancellation for cutoff guard');
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));

        try {
            $changes->withdrawBeforeEffectiveTime($order, 2, $actor, 'reject withdrawal at Add-on cutoff');
            self::fail('A scheduled Add-on cancellation was withdrawn at its effective time.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Scheduled Purchased Add-on change can only be withdrawn before its effective time.',
                $exception->getMessage());
        }
        self::assertSame('pending', $orders->snapshot($order)['state']);
        self::assertSame('active', $addons->snapshot($addon)['state']);
    }

    public function test_scheduled_addon_withdrawal_rejects_order_bound_to_another_entitlement_scope(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor,
            'create Add-on for withdrawal scope binding');
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
            'activate Add-on for withdrawal scope binding');
        $orders = new CommercialOrderStore($this);
        $changes = new CommercialPurchasedAddonChangeStore($orders, $addons);
        $order = $changes->createCancellationDraft(new CommercialPurchasedAddonCancellationDefinition(
            $addon, 2, 'addon:cancellation:withdraw-scope-binding'), $actor,
            'schedule Add-on cancellation for scope binding');
        $orders->submit($order, 1, $actor, 'submit Add-on cancellation for scope binding');
        DB::table('commercial_orders')->where('id', $order->value)
            ->update(['subject_reference' => 'organization:different-scope']);

        try {
            $changes->withdrawBeforeEffectiveTime($order, 2, $actor,
                'reject Add-on cancellation withdrawal across scopes');
            self::fail('A cancellation order bound to another entitlement scope was withdrawn.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Scheduled Purchased Add-on source is unavailable for withdrawal.',
                $exception->getMessage());
        }

        self::assertSame('pending', $orders->snapshot($order)['state']);
        self::assertSame('active', $addons->snapshot($addon)['state']);
        self::assertSame(2, DB::table('commercial_purchased_addon_history')->where('addon_id', $addon->value)->count());
    }

    public function test_addon_creation_rejects_changed_terms_under_the_same_idempotency_key(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $definition = $this->definition($subscription);
        $created = $addons->createPending($definition, $actor, 'create idempotent add-on');
        $changed = new CommercialPurchasedAddonDefinition(
            $definition->type,
            $definition->subjectReference,
            $definition->commercialAccountReference,
            $definition->addonReference,
            $definition->addonVersion,
            $definition->idempotencyKey,
            $definition->baseSubscription,
            $definition->independentServiceReference,
            ['terms_reference' => 'different.addon.terms.v2'],
            $definition->effectiveFrom,
            $definition->effectiveUntil,
        );

        try {
            $addons->createPending($changed, $actor, 'reject conflicting add-on retry');
            self::fail('Changed accepted add-on terms reused an existing idempotency key.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on idempotency key conflicts.', $exception->getMessage());
        }
        self::assertSame(1, DB::table('commercial_purchased_addons')
            ->where('subject_reference', $definition->subjectReference)
            ->where('commercial_account_reference', $definition->commercialAccountReference)->count());
        self::assertSame(1, DB::table('commercial_purchased_addon_history')
            ->where('addon_id', $created->value)->count());
    }

    public function test_addon_transition_replay_requires_the_original_authority_binding(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor, 'create replay-bound add-on');
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor, 'activate replay-bound add-on');

        $otherActor = CanonicalIdentifier::generate();
        try {
            $addons->transition($addon, 1, CommercialAddonState::Active, $otherActor,
                'activate replay-bound add-on');
            self::fail('A different actor replayed the prior add-on transition.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on is unavailable for transition.', $exception->getMessage());
        }
        self::assertSame('active', DB::table('commercial_purchased_addons')->where('id', $addon->value)
            ->value('state'));
        self::assertSame(2, DB::table('commercial_purchased_addon_history')->where('addon_id', $addon->value)->count());

        $this->deniedOperation = 'commercial_purchased_addons.transition';
        try {
            $addons->transition($addon, 1, CommercialAddonState::Active, $actor,
                'activate replay-bound add-on');
            self::fail('A transition replay bypassed current authorization.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on renewal denied.', $exception->getMessage());
        }
    }

    public function test_changed_addon_terms_without_a_matching_fingerprint_cannot_activate(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor, 'create accepted add-on terms');
        DB::table('commercial_purchased_addons')->where('id', $addon->value)->update([
            'accepted_terms' => json_encode(['terms_reference' => 'changed.addon.terms.v2'], JSON_THROW_ON_ERROR),
        ]);

        try {
            $addons->transition($addon, 1, CommercialAddonState::Active, $actor, 'reject altered add-on terms');
            self::fail('Purchased add-on with altered accepted terms was activated.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Purchased add-on accepted terms integrity check failed.', $error->getMessage());
        }
        self::assertSame('pending_activation', DB::table('commercial_purchased_addons')->where('id', $addon->value)
            ->value('state'));
    }

    public function test_snapshot_rejects_addon_terms_without_a_matching_fingerprint(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor,
            'create add-on for snapshot integrity');
        DB::table('commercial_purchased_addons')->where('id', $addon->value)->update([
            'accepted_terms' => json_encode(['terms_reference' => 'changed.snapshot.terms'], JSON_THROW_ON_ERROR),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Purchased add-on accepted terms integrity check failed.');
        $addons->snapshot($addon);
    }

    public function test_changed_addon_terms_cannot_bypass_integrity_checks_through_cancellation(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor, 'create add-on terms');
        DB::table('commercial_purchased_addons')->where('id', $addon->value)->update([
            'accepted_terms' => json_encode(['terms_reference' => 'changed.addon.terms.v2'], JSON_THROW_ON_ERROR),
        ]);

        try {
            $addons->transition($addon, 1, CommercialAddonState::Cancelled, $actor,
                'reject transition against altered add-on terms');
            self::fail('A purchased add-on with altered accepted terms was transitioned.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on accepted terms integrity check failed.', $exception->getMessage());
        }
        self::assertSame('pending_activation', DB::table('commercial_purchased_addons')->where('id', $addon->value)
            ->value('state'));
        self::assertSame(1, DB::table('commercial_purchased_addon_history')->where('addon_id', $addon->value)->count());
    }

    public function test_addon_activation_rejects_a_base_subscription_with_changed_accepted_terms(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor, 'create accepted add-on terms');
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'accepted_terms' => json_encode(['price_reference' => 'changed.price'], JSON_THROW_ON_ERROR),
        ]);

        try {
            $addons->transition($addon, 1, CommercialAddonState::Active, $actor, 'reject altered base terms');
            self::fail('Purchased add-on activated against altered base subscription terms.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Subscription accepted terms integrity check failed.', $error->getMessage());
        }
        self::assertSame('pending_activation', DB::table('commercial_purchased_addons')->where('id', $addon->value)
            ->value('state'));
    }

    public function test_addon_cannot_activate_early_or_restore_past_the_base_cutoff(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:addon-test', 'commercial-account:addon-test',
            'addon.feature.analytics', 1, 'addon:validity-window', $subscription, null,
            ['terms_reference' => 'approved.addon.terms.v1'],
            new DateTimeImmutable('2028-02-01T00:00:00Z'), new DateTimeImmutable('2030-01-01T00:00:00Z'),
        ), $actor, 'prepare independent validity window');
        $this->travelTo(new DateTimeImmutable('2028-01-01T00:00:00Z'));
        try {
            $addons->transition($addon, 1, CommercialAddonState::Active, $actor, 'deny premature activation');
            self::fail('Future add-on became active.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('add-on term', $error->getMessage());
        }
        $this->travelTo(new DateTimeImmutable('2028-02-01T00:00:00Z'));
        $addons->transition($addon, 1, CommercialAddonState::Active, $actor, 'activate at start');
        $addons->transition($addon, 2, CommercialAddonState::Suspended, $actor, 'suspend add-on');
        foreach (['2029-01-01' => 'base term', '2030-01-01' => 'add-on term'] as $day => $errorText) {
            $this->travelTo(new DateTimeImmutable($day.'T00:00:00Z'));
            try {
                $addons->transition($addon, 3, CommercialAddonState::Active, $actor, 'deny expired restoration');
                self::fail('Expired term restored.');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($errorText, $error->getMessage());
            }
            self::assertSame('suspended', $addons->snapshot($addon)['state']);
        }
    }

    public function test_rejects_terminal_revival_and_wrong_base_binding(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $definition = $this->definition($subscription);
        $addon = $addons->createPending($definition, $actor, 'create add-on for terminal test');
        $addons->transition($addon, 1, CommercialAddonState::Cancelled,
            $actor, 'cancel add-on');

        try {
            $addons->transition($addon, 2, CommercialAddonState::Active,
                $actor, 'reject terminal revival');
            self::fail('A cancelled add-on was revived.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('transition', strtolower($exception->getMessage()));
        }

        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:other', 'main-portal:direct',
        ), $actor, 'register mismatched binding account');
        try {
            $addons->createPending(new CommercialPurchasedAddonDefinition(
                CommercialAddonType::Feature, 'organization:other', 'commercial-account:other',
                'addon.feature.analytics', 1, 'addon:mismatched-base', $subscription, null,
                $definition->acceptedTerms, $definition->effectiveFrom, $definition->effectiveUntil,
            ), $actor, 'reject mismatched base subscription');
            self::fail('A mismatched base subscription binding was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('binding', strtolower($exception->getMessage()));
        }
    }

    public function test_schedules_a_non_overlapping_addon_renewal_with_lineage(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $current = $addons->createPending($this->definition($subscription), $actor,
            'create current add-on term');
        $addons->transition($current, 1, CommercialAddonState::Active, $actor,
            'activate current add-on term');

        $renewal = $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition(
            $current,
            new CommercialPurchasedAddonDefinition(
                CommercialAddonType::Feature,
                'organization:addon-test',
                'commercial-account:addon-test',
                'addon.feature.analytics',
                1,
                'addon:renewal:non-overlap',
                $subscription,
                null,
                ['terms_reference' => 'approved.addon.terms.v2'],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ),
        ), $actor, 'schedule accepted add-on renewal');

        self::assertSame('pending_activation', DB::table('commercial_purchased_addons')
            ->where('id', $renewal->value)->value('state'));
        self::assertSame($current->value, DB::table('commercial_purchased_addons')
            ->where('id', $renewal->value)->value('replaces_addon_id'));
    }

    public function test_addon_renewal_replay_returns_the_exact_replacement_and_rejects_changed_terms(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $current = $addons->createPending($this->definition($subscription), $actor,
            'create idempotent add-on renewal source');
        $addons->transition($current, 1, CommercialAddonState::Active, $actor,
            'activate idempotent add-on renewal source');
        $replacement = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature,
            'organization:addon-test',
            'commercial-account:addon-test',
            'addon.feature.analytics',
            1,
            'addon:renewal:idempotent',
            $subscription,
            null,
            ['terms_reference' => 'approved.addon.terms.v2'],
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        );
        $renewal = $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition($current, $replacement),
            $actor, 'schedule idempotent add-on renewal');

        $this->deniedOperation = 'commercial_purchased_addons.renew';
        try {
            $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition($current, $replacement), $actor,
                'deny add-on renewal replay');
            self::fail('An unauthorized add-on renewal replay returned the existing replacement.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on renewal denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame($renewal->value, $addons->scheduleRenewal(
            new CommercialPurchasedAddonRenewalDefinition($current, $replacement), $actor,
            'replay idempotent add-on renewal',
        )->value);
        self::assertSame(1, DB::table('commercial_purchased_addons')
            ->where('replaces_addon_id', $current->value)->count());

        try {
            $addons->createPending($replacement, $actor, 'reject renewal as a new add-on purchase');
            self::fail('A renewal was replayed through the new-purchase operation.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on idempotency key conflicts.', $exception->getMessage());
        }

        $changed = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature,
            'organization:addon-test',
            'commercial-account:addon-test',
            'addon.feature.analytics',
            1,
            'addon:renewal:idempotent',
            $subscription,
            null,
            ['terms_reference' => 'approved.addon.terms.v3'],
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        );
        $this->expectExceptionMessage('renewal idempotency key conflicts');
        $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition($current, $changed), $actor,
            'reject changed add-on renewal replay');
    }

    public function test_addon_renewal_can_follow_the_recorded_base_subscription_renewal(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $current = $addons->createPending($this->definition($subscription), $actor, 'create current add-on term');
        $addons->transition($current, 1, CommercialAddonState::Active, $actor, 'activate current add-on term');

        $baseRenewal = CommercialSubscriptionTestSupport::store($this)->scheduleRenewal(
            new CommercialSubscriptionRenewalDefinition($subscription, new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer, 'organization:addon-test', 'commercial-account:addon-test',
                'customer.base.addon-test', 1,
                ['price_reference' => 'approved.price.addon.v2', 'policy_reference' => 'approved.policy.addon'],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'), new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            )), $actor, 'renew base subscription');

        $addonRenewal = $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition(
            $current, new CommercialPurchasedAddonDefinition(
                CommercialAddonType::Feature, 'organization:addon-test', 'commercial-account:addon-test',
                'addon.feature.analytics', 1, 'addon:renewal:base-descendant', $baseRenewal, null,
                ['terms_reference' => 'approved.addon.terms.v2'],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'), new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ),
        ), $actor, 'renew add-on with its base subscription');

        self::assertSame($baseRenewal->value, DB::table('commercial_purchased_addons')
            ->where('id', $addonRenewal->value)->value('base_subscription_id'));
        self::assertSame($current->value, DB::table('commercial_purchased_addons')
            ->where('id', $addonRenewal->value)->value('replaces_addon_id'));
    }

    public function test_capacity_addon_quantity_reduction_uses_accepted_next_term_and_preserves_allocations(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures(capacityAddon: true);
        $current = $addons->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Capacity, 'organization:addon-test', 'commercial-account:addon-test',
            'addon.capacity.users', 1, 'addon:capacity:quantity-two', $subscription, null,
            ['terms_reference' => 'approved.capacity.terms.v1', 'quantity' => 2],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        ), $actor, 'accept current capacity Add-on quantity');
        $addons->transition($current, 1, CommercialAddonState::Active, $actor,
            'activate current capacity Add-on quantity');
        $currentTerms = $addons->snapshot($current)['accepted_terms'] ?? null;
        self::assertIsArray($currentTerms);
        $currentContributions = $currentTerms['capacity_contributions'] ?? null;
        self::assertIsArray($currentContributions);
        self::assertCount(1, $currentContributions);
        self::assertIsArray($currentContributions[0]);
        self::assertSame(3, $currentContributions[0]['per_unit_contribution'] ?? null);

        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $nextAddonVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType,
            'addon.capacity.users',
            2,
            [
                'addon_type' => 'capacity',
                'eligible_families' => ['customer'],
                'compatible_products' => [[
                    'product_reference' => 'customer.base.addon-test',
                    'product_version' => 1,
                ]],
                'entitlement_bindings' => [],
                'capacity_bindings' => [[
                    'capacity_reference' => 'capacity.addon-test',
                    'capacity_version' => 1,
                ]],
                'capacity_contributions' => [[
                    'capacity_reference' => 'capacity.addon-test',
                    'capacity_version' => 1,
                    'measurement_unit' => 'user',
                    'composition' => 'additive',
                    'per_unit_contribution' => 2,
                ]],
                'independent_service_eligible' => false,
                'minimum_quantity' => 1,
                'maximum_quantity' => 4,
                'stackable' => true,
            ],
        ), $actor, 'register next versioned capacity Add-on contribution');
        $catalogue->transitionVersion($nextAddonVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish next versioned capacity Add-on contribution');
        $pinnedTerms = $addons->snapshot($current)['accepted_terms'] ?? null;
        self::assertIsArray($pinnedTerms);
        $pinnedContributions = $pinnedTerms['capacity_contributions'] ?? null;
        self::assertIsArray($pinnedContributions);
        self::assertCount(1, $pinnedContributions);
        self::assertIsArray($pinnedContributions[0]);
        self::assertSame(3, $pinnedContributions[0]['per_unit_contribution'] ?? null);

        [$capacityBinding] = (new CommercialSubscriptionCapacityBindingStore)->forSubscription(
            $subscription, 'customer.base.addon-test', 1, 'capacity.addon-test',
        );
        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $baseRenewal = $subscriptions->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
            $subscription,
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer, 'organization:addon-test', 'commercial-account:addon-test',
                'customer.base.addon-test', 1,
                ['price_reference' => 'approved.price.addon.v2', 'policy_reference' => 'approved.policy.addon'],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ),
            [$capacityBinding],
        ), $actor, 'schedule base renewal for reduced capacity Add-on');
        $reduced = $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition(
            $current,
            new CommercialPurchasedAddonDefinition(
                CommercialAddonType::Capacity, 'organization:addon-test', 'commercial-account:addon-test',
                'addon.capacity.users', 2, 'addon:capacity:quantity-one-renewal', $baseRenewal, null,
                ['terms_reference' => 'approved.capacity.terms.v2', 'quantity' => 1],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ),
        ), $actor, 'accept reduced capacity quantity for next term');
        $acceptedTerms = DB::table('commercial_purchased_addons')->where('id', $reduced->value)
            ->value('accepted_terms');
        self::assertIsString($acceptedTerms);
        $accepted = json_decode($acceptedTerms, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($accepted);
        self::assertSame(1, $accepted['quantity']);
        $capacityContributions = $accepted['capacity_contributions'] ?? null;
        self::assertIsArray($capacityContributions);
        self::assertCount(1, $capacityContributions);
        self::assertIsArray($capacityContributions[0]);
        self::assertSame(2, $capacityContributions[0]['per_unit_contribution'] ?? null);
        self::assertSame(2, DB::table('commercial_purchased_addons')->where('id', $reduced->value)
            ->value('addon_version'));

        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        CommercialSubscriptionTestSupport::activate($subscriptions, $baseRenewal, 1, $actor,
            'activate next base term for reduced Add-on');
        $addons->transition($current, 2, CommercialAddonState::Expired, $actor,
            'expire prior capacity Add-on at the accepted boundary');
        $addons->transition($reduced, 1, CommercialAddonState::Active, $actor,
            'activate reduced capacity Add-on at the accepted boundary');
        DB::table('capacity_pools')->insert([
            'pool_key' => 'users.addon-test.pool', 'limit_value' => 1, 'version' => 1,
        ]);
        foreach (range(1, 4) as $index) {
            $attempt = CanonicalIdentifier::generate();
            DB::table('execution_attempts')->insert([
                'id' => $attempt->value, 'owner' => 'Commercial', 'operation' => 'commercial.capacity.reserve',
                'context_key' => 'existing-capacity-'.$index, 'request_key' => $attempt->value,
                'fingerprint' => hash('sha256', $attempt->value), 'request_binding' => null,
                'status' => 'pending', 'created_at' => now(),
            ]);
            DB::table('capacity_allocations')->insert([
                'id' => CanonicalIdentifier::generate()->value, 'pool_key' => 'users.addon-test.pool',
                'subject_key' => 'existing-capacity-'.$index, 'attempt_id' => $attempt->value,
                'state' => 'consumed', 'expires_at' => now()->addDay(), 'created_at' => now(),
            ]);
        }
        $attempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $attempt->value, 'owner' => 'Commercial', 'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test', 'request_key' => $attempt->value,
            'fingerprint' => hash('sha256', $attempt->value), 'request_binding' => null,
            'status' => 'pending', 'created_at' => now(),
        ]);
        try {
            (new CommercialCapacityReservation(new CapacityReservation))->reserve(
                $baseRenewal, 'capacity.addon-test', 'organization:addon-test', $attempt->value, 60,
            );
            self::fail('The reduced next-term Add-on quantity did not reduce effective Capacity.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Capacity unavailable.', $exception->getMessage());
        }
        self::assertSame(4, DB::table('capacity_allocations')->where('pool_key', 'users.addon-test.pool')
            ->where('state', 'consumed')->count());
    }

    public function test_base_renewal_allows_an_overlapping_addon_compatible_with_the_replacement_product(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $currentAddonDefinition = $this->definition($subscription);
        $currentAddon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            $currentAddonDefinition->type,
            $currentAddonDefinition->subjectReference,
            $currentAddonDefinition->commercialAccountReference,
            $currentAddonDefinition->addonReference,
            $currentAddonDefinition->addonVersion,
            'addon:base-renewal:compatible',
            $currentAddonDefinition->baseSubscription,
            null,
            $currentAddonDefinition->acceptedTerms,
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        ), $actor, 'create Add-on spanning compatible base terms');
        $addons->transition($currentAddon, 1, CommercialAddonState::Active, $actor,
            'activate Add-on spanning compatible base terms');

        $renewal = CommercialSubscriptionTestSupport::store($this)->scheduleRenewal(
            new CommercialSubscriptionRenewalDefinition($subscription, new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer, 'organization:addon-test', 'commercial-account:addon-test',
                'customer.base.addon-test', 1,
                ['price_reference' => 'approved.price.addon.renewal', 'policy_reference' => 'approved.policy.addon'],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            )), $actor, 'renew with compatible purchased Add-on');

        self::assertSame($subscription->value,
            DB::table('commercial_subscriptions')->where('id', $renewal->value)->value('replaces_subscription_id'));
        self::assertSame(CommercialAddonState::Active->value,
            DB::table('commercial_purchased_addons')->where('id', $currentAddon->value)->value('state'));
    }

    public function test_compatible_active_capacity_addon_remains_effective_across_base_renewal_lineage(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures(capacityAddon: true);
        $currentAddon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Capacity,
            'organization:addon-test',
            'commercial-account:addon-test',
            'addon.capacity.users',
            1,
            'addon:base-renewal:capacity-lineage',
            $subscription,
            null,
            ['terms_reference' => 'approved.capacity.terms.lineage', 'quantity' => 1],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        ), $actor, 'create capacity Add-on spanning compatible base terms');
        $addons->transition($currentAddon, 1, CommercialAddonState::Active, $actor,
            'activate capacity Add-on spanning compatible base terms');
        $acceptedFingerprint = DB::table('commercial_purchased_addons')->where('id', $currentAddon->value)
            ->value('accepted_terms_fingerprint');

        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $renewal = $subscriptions->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
            $subscription, new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer, 'organization:addon-test', 'commercial-account:addon-test',
                'customer.base.addon-test', 1,
                ['price_reference' => 'approved.price.addon.renewal', 'policy_reference' => 'approved.policy.addon'],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ),
        ), $actor, 'renew base with compatible Capacity Add-on');
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        CommercialSubscriptionTestSupport::activate($subscriptions, $renewal, 1, $actor,
            'activate replacement base subscription with compatible Add-on');

        DB::table('capacity_pools')->insert([
            'pool_key' => 'users.addon-test.pool', 'limit_value' => 1, 'version' => 1,
        ]);
        $existingAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $existingAttempt->value, 'owner' => 'Commercial', 'operation' => 'commercial.capacity.reserve',
            'context_key' => 'existing-capacity', 'request_key' => $existingAttempt->value,
            'fingerprint' => hash('sha256', $existingAttempt->value), 'request_binding' => null,
            'status' => 'pending', 'created_at' => now(),
        ]);
        $ledger = new CapacityReservation;
        $existingAllocation = $ledger->reserve('users.addon-test.pool', 'existing-capacity',
            $existingAttempt->value, 60);
        $ledger->convert('users.addon-test.pool', $existingAllocation, $existingAttempt->value);

        $attempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $attempt->value, 'owner' => 'Commercial', 'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:addon-test', 'request_key' => $attempt->value,
            'fingerprint' => hash('sha256', $attempt->value), 'request_binding' => null,
            'status' => 'pending', 'created_at' => now(),
        ]);
        $allocation = (new CommercialCapacityReservation($ledger))->reserve(
            $renewal, 'capacity.addon-test', 'organization:addon-test', $attempt->value, 60,
        );

        self::assertNotSame('', $allocation);
        self::assertSame($acceptedFingerprint, DB::table('commercial_purchased_addons')
            ->where('id', $currentAddon->value)->value('accepted_terms_fingerprint'));
        self::assertSame($subscription->value, DB::table('commercial_purchased_addons')
            ->where('id', $currentAddon->value)->value('base_subscription_id'));
    }

    public function test_base_renewal_rejects_an_overlapping_addon_incompatible_with_the_replacement_product(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $currentAddonDefinition = $this->definition($subscription);
        $currentAddon = $addons->createPending(new CommercialPurchasedAddonDefinition(
            $currentAddonDefinition->type,
            $currentAddonDefinition->subjectReference,
            $currentAddonDefinition->commercialAccountReference,
            $currentAddonDefinition->addonReference,
            $currentAddonDefinition->addonVersion,
            'addon:base-renewal:incompatible',
            $currentAddonDefinition->baseSubscription,
            null,
            $currentAddonDefinition->acceptedTerms,
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        ), $actor, 'create add-on spanning the next base term');
        $addons->transition($currentAddon, 1, CommercialAddonState::Active, $actor,
            'activate add-on spanning the next base term');

        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $targetVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.base.no-addons', 1,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register replacement Product without Add-on support');
        $catalogue->transitionVersion($targetVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish replacement Product without Add-on support');
        $targetId = DB::table('commercial_catalogues')->where('stable_reference', 'customer.base.no-addons')->value('id');
        self::assertIsString($targetId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($targetId),
            CommercialCatalogueRecordState::Active, $actor, 'activate replacement Product without Add-on support');

        try {
            CommercialSubscriptionTestSupport::store($this)->scheduleRenewal(
                new CommercialSubscriptionRenewalDefinition($subscription, new CommercialSubscriptionDefinition(
                    CommercialSubscriptionFamily::Customer, 'organization:addon-test', 'commercial-account:addon-test',
                    'customer.base.no-addons', 1,
                    ['price_reference' => 'approved.price.no-addons', 'policy_reference' => 'approved.policy.addon'],
                    new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                    new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
                )), $actor, 'reject renewal with unresolved incompatible Add-on');
            self::fail('A base renewal ignored an overlapping incompatible purchased Add-on.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Existing purchased add-on requires explicit resolution before base subscription renewal.',
                $exception->getMessage(),
            );
        }
        self::assertFalse(DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $subscription->value)->exists());
        self::assertSame(CommercialAddonState::Active->value,
            DB::table('commercial_purchased_addons')->where('id', $currentAddon->value)->value('state'));
    }

    public function test_addon_renewal_cannot_move_to_an_unrelated_new_base_subscription(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $current = $addons->createPending($this->definition($subscription), $actor, 'create current add-on term');
        $addons->transition($current, 1, CommercialAddonState::Active, $actor, 'activate current add-on term');
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        CommercialSubscriptionTestSupport::cancelAtTermEnd($this, $subscription, 2, $actor,
            'end old base subscription');
        $unrelatedBase = CommercialSubscriptionTestSupport::store($this)->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:addon-test', 'commercial-account:addon-test',
            'customer.base.addon-test', 1,
            ['price_reference' => 'approved.price.new', 'policy_reference' => 'approved.policy.addon'],
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'), new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        ), $actor, 'create independent base subscription');

        try {
            $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition($current,
                new CommercialPurchasedAddonDefinition(
                    CommercialAddonType::Feature, 'organization:addon-test', 'commercial-account:addon-test',
                    'addon.feature.analytics', 1, 'addon:renewal:unrelated-base', $unrelatedBase, null,
                    ['terms_reference' => 'approved.addon.terms.v2'],
                    new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                    new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
                )), $actor, 'reject add-on move to unrelated base');
            self::fail('An add-on renewal moved to an unrelated base subscription.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on renewal binding is unavailable.', $exception->getMessage());
        }
        self::assertFalse(DB::table('commercial_purchased_addons')->where('replaces_addon_id', $current->value)->exists());
    }

    public function test_addon_renewal_rejects_changed_current_terms(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $current = $addons->createPending($this->definition($subscription), $actor, 'create current add-on term');
        $addons->transition($current, 1, CommercialAddonState::Active, $actor, 'activate current add-on term');
        DB::table('commercial_purchased_addons')->where('id', $current->value)->update([
            'accepted_terms' => json_encode(['terms_reference' => 'changed.addon.terms'], JSON_THROW_ON_ERROR),
        ]);

        try {
            $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition($current,
                new CommercialPurchasedAddonDefinition(
                    CommercialAddonType::Feature, 'organization:addon-test', 'commercial-account:addon-test',
                    'addon.feature.analytics', 1, 'addon:renewal:changed-current', $subscription, null,
                    ['terms_reference' => 'approved.addon.terms.v2'],
                    new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                    new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
                )), $actor, 'reject renewal from altered current terms');
            self::fail('Purchased add-on with altered terms was renewed.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Purchased add-on accepted terms integrity check failed.', $error->getMessage());
        }
        self::assertFalse(DB::table('commercial_purchased_addons')->where('replaces_addon_id', $current->value)->exists());
    }

    public function test_rejects_an_addon_renewal_that_overlaps_the_current_term(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $subscription, $addons] = $this->fixtures();
        $current = $addons->createPending($this->definition($subscription), $actor,
            'create current add-on term');
        $addons->transition($current, 1, CommercialAddonState::Active, $actor,
            'activate current add-on term');

        $this->expectExceptionMessage('overlap');
        $addons->scheduleRenewal(new CommercialPurchasedAddonRenewalDefinition(
            $current,
            new CommercialPurchasedAddonDefinition(
                CommercialAddonType::Feature,
                'organization:addon-test',
                'commercial-account:addon-test',
                'addon.feature.analytics',
                1,
                'addon:renewal:overlap',
                $subscription,
                null,
                ['terms_reference' => 'approved.addon.terms.v2'],
                new DateTimeImmutable('2028-06-01T00:00:00+00:00'),
                new DateTimeImmutable('2029-06-06T00:00:00+00:00'),
            ),
        ), $actor, 'reject overlapping add-on renewal');
    }

    public function test_expiration_transition_requires_the_effective_term_to_end(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $addon = $addons->createPending($this->definition($subscription), $actor, 'create expiring add-on');

        try {
            $addons->transition($addon, 1, CommercialAddonState::Expired, $actor,
                'reject early add-on expiration');
            self::fail('An active-term add-on was expired early.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on validity has not expired.', $exception->getMessage());
        }

        $expiredDefinition = new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:addon-test', 'commercial-account:addon-test',
            'addon.feature.analytics', 1, 'addon:expired', $subscription, null,
            ['terms_reference' => 'approved.addon.terms.v1'],
            now()->subDays(2)->toDateTimeImmutable(), now()->subMinute()->toDateTimeImmutable(),
        );
        $expiredAddon = $addons->createPending($expiredDefinition, $actor, 'create ended add-on');
        self::assertSame(2, $addons->transition($expiredAddon, 1, CommercialAddonState::Expired, $actor,
            'expire ended add-on term'));
    }

    public function test_rejects_unavailable_catalogue_and_binding_states_without_accepting_an_addon(): void
    {
        [$actor, $subscription, $addons] = $this->fixtures();
        $definition = $this->definition($subscription);
        $catalogue = DB::table('commercial_catalogues')->where('stable_reference', $definition->addonReference);
        $product = DB::table('commercial_catalogues')->where('stable_reference', 'customer.base.addon-test');

        try {
            $addons->transition(CanonicalIdentifier::generate(), 99, CommercialAddonState::Active,
                $actor, 'reject missing addon transition');
            self::fail('A missing purchased add-on transition was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on is unavailable for transition.', $exception->getMessage());
        }

        $catalogue->update(['state' => CommercialCatalogueRecordState::Inactive->value]);
        try {
            $addons->createPending($definition, $actor, 'reject inactive addon catalogue');
            self::fail('An inactive add-on catalogue was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on catalogue definition is not eligible.', $exception->getMessage());
        }
        $catalogue->update(['state' => CommercialCatalogueRecordState::Active->value]);

        $productId = $product->value('id');
        self::assertIsString($productId);
        $catalogueStore = new CommercialCatalogueDefinitionStore($this);
        $productIdentifier = CanonicalIdentifier::fromString($productId);
        $catalogueStore->transitionCatalogue($productIdentifier, CommercialCatalogueRecordState::Inactive, $actor,
            'preserve base contract add-on compatibility after sale closure');
        $acceptedAgainstInactiveProduct = $addons->createPending($definition, $actor,
            'accept compatible add-on for existing base contract');
        $addons->transition($acceptedAgainstInactiveProduct, 1, CommercialAddonState::Active, $actor,
            'activate compatible add-on for existing base contract');
        self::assertSame(CommercialAddonState::Active->value, DB::table('commercial_purchased_addons')
            ->where('id', $acceptedAgainstInactiveProduct->value)->value('state'));
        $catalogueStore->transitionCatalogue($productIdentifier, CommercialCatalogueRecordState::Active, $actor,
            'restore base product sale eligibility fixture');

        DB::table('commercial_catalogue_versions')->where('catalogue_id', $productId)->update([
            'definition' => json_encode([
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
        try {
            $addons->createPending($this->withIdempotencyKey($definition, 'addon:incompatible-product'), $actor,
                'reject incompatible addon product');
            self::fail('An add-on incompatible with the base product was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on is incompatible with the base product.', $exception->getMessage());
        }

        DB::table('commercial_catalogue_versions')->where('catalogue_id', $productId)->update([
            'definition' => json_encode([
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => ['feature'],
                'restriction_references' => [], 'override_references' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'state' => CommercialSubscriptionState::Cancelled->value,
        ]);
        try {
            $addons->createPending($this->withIdempotencyKey($definition, 'addon:cancelled-subscription'), $actor,
                'reject cancelled base subscription');
            self::fail('A cancelled base subscription accepted an add-on.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Purchased add-on base subscription is not eligible.', $exception->getMessage());
        }
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'state' => CommercialSubscriptionState::Active->value,
        ]);

    }

    public function test_addon_publication_requires_exact_published_product_and_entitlement_versions(): void
    {
        [$actor] = $this->fixtures();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        foreach ([
            ['addon.feature.wrong-product-version', 2,
                [['entitlement_reference' => 'feature.addon-test', 'entitlement_version' => 1]],
                'Commercial add-on Product compatibility has no exact Published version.'],
            ['addon.feature.missing-entitlement', 1,
                [['entitlement_reference' => 'feature.missing', 'entitlement_version' => 1]],
                'Commercial add-on Entitlement binding has no exact Published version.'],
        ] as [$reference, $productVersion, $entitlements, $message]) {
            $version = $catalogue->registerDraft(new CommercialCatalogueDefinition(
                CommercialCatalogueRecordType::AddonType, $reference, 1,
                ['addon_type' => 'feature', 'eligible_families' => ['customer'],
                    'compatible_products' => [['product_reference' => 'customer.base.addon-test',
                        'product_version' => $productVersion]],
                    'entitlement_bindings' => $entitlements, 'capacity_bindings' => [],
                    'independent_service_eligible' => false],
            ), $actor, 'register Add-on with an unresolved exact binding');
            try {
                $catalogue->transitionVersion($version, 1, CommercialCatalogueVersionState::Published,
                    $actor, 'reject Add-on with an unresolved exact binding');
                self::fail('An Add-on was published without its exact Published dependency.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame($message, $exception->getMessage());
            }
            self::assertSame(CommercialCatalogueVersionState::Draft->value,
                DB::table('commercial_catalogue_versions')->where('id', $version->value)->value('state'));
        }
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,CommercialPurchasedAddonStore} */
    private function fixtures(
        bool $productIncludesAddonEntitlement = false,
        int $addonMinimumQuantity = 1,
        int $addonMaximumQuantity = 1,
        bool $addonStackable = false,
        bool $capacityAddon = false,
    ): array {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $entitlementVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Entitlement, 'feature.addon-test', 1,
            ['value_type' => 'boolean', 'unit' => 'enabled', 'context' => 'customer', 'composition' => 'boolean'],
        ), $actor, 'register add-on fixture entitlement');
        $catalogue->transitionVersion($entitlementVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish add-on fixture entitlement');
        $capacityReferences = [];
        $allowedAddonTypes = ['feature'];
        if ($capacityAddon) {
            $capacityVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
                CommercialCatalogueRecordType::Capacity, 'capacity.addon-test', 1,
                ['kind' => 'client', 'measurement_reference' => 'measurement.addon-users',
                    'reservation_reference' => 'users.addon-test.pool', 'restriction_references' => [],
                    'measurement_unit' => 'user'],
            ), $actor, 'register exact Add-on Capacity version');
            $catalogue->transitionVersion($capacityVersion, 1, CommercialCatalogueVersionState::Published,
                $actor, 'publish exact Add-on Capacity version');
            $capacityReferences = ['capacity.addon-test'];
            $allowedAddonTypes[] = 'capacity';
        }
        $productVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.base.addon-test', 1,
            ['family' => 'customer', 'module_references' => [],
                'entitlement_references' => $productIncludesAddonEntitlement ? ['feature.addon-test'] : [],
                'capacity_references' => $capacityReferences, 'compatibility_references' => [],
                'allowed_addon_types' => $allowedAddonTypes,
                'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register add-on base product');
        $catalogue->transitionVersion($productVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish add-on base product');
        $productIdValue = DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.base.addon-test')->value('id');
        self::assertIsString($productIdValue);
        $productId = CanonicalIdentifier::fromString($productIdValue);
        $catalogue->transitionCatalogue($productId, CommercialCatalogueRecordState::Active, $actor,
            'activate add-on base product');

        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:addon-test', 'main-portal:direct',
        ), $actor, 'register add-on commercial account');

        $addonType = $capacityAddon ? 'capacity' : 'feature';
        $addonReference = $capacityAddon ? 'addon.capacity.users' : 'addon.feature.analytics';
        $addonDefinition = ['addon_type' => $addonType, 'eligible_families' => ['customer'],
            'compatible_products' => [['product_reference' => 'customer.base.addon-test', 'product_version' => 1]],
            'entitlement_bindings' => $capacityAddon ? []
                : [['entitlement_reference' => 'feature.addon-test', 'entitlement_version' => 1]],
            'capacity_bindings' => $capacityAddon
                ? [['capacity_reference' => 'capacity.addon-test', 'capacity_version' => 1]] : [],
            'independent_service_eligible' => false,
            'minimum_quantity' => $addonMinimumQuantity, 'maximum_quantity' => $addonMaximumQuantity,
            'stackable' => $addonStackable];
        if ($capacityAddon) {
            $addonDefinition['capacity_contributions'] = [[
                'capacity_reference' => 'capacity.addon-test', 'capacity_version' => 1,
                'measurement_unit' => 'user', 'composition' => 'additive', 'per_unit_contribution' => 3,
            ]];
            $addonDefinition['minimum_quantity'] = 1;
            $addonDefinition['maximum_quantity'] = 4;
            $addonDefinition['stackable'] = true;
        }
        $addonVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::AddonType, $addonReference, 1, $addonDefinition,
        ), $actor, 'register fixture Add-on');
        $catalogue->transitionVersion($addonVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish feature add-on');
        $addonIdValue = DB::table('commercial_catalogues')
            ->where('stable_reference', $addonReference)->value('id');
        self::assertIsString($addonIdValue);
        $addonId = CanonicalIdentifier::fromString($addonIdValue);
        $catalogue->transitionCatalogue($addonId, CommercialCatalogueRecordState::Active, $actor,
            'activate fixture Add-on');

        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $subscription = $subscriptions->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:addon-test', 'commercial-account:addon-test',
            'customer.base.addon-test', 1,
            ['price_reference' => 'approved.price.addon', 'policy_reference' => 'approved.policy.addon'],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'), new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        ), $actor, 'create add-on base subscription');
        CommercialSubscriptionTestSupport::activate($subscriptions, $subscription, 1, $actor,
            'activate add-on base subscription');

        return [$actor, $subscription, new CommercialPurchasedAddonStore($this)];
    }

    private function definition(CanonicalIdentifier $subscription): CommercialPurchasedAddonDefinition
    {
        return new CommercialPurchasedAddonDefinition(
            CommercialAddonType::Feature, 'organization:addon-test', 'commercial-account:addon-test',
            'addon.feature.analytics', 1, 'addon:purchase:fixture', $subscription, null,
            ['terms_reference' => 'approved.addon.terms.v1'],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'), new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );
    }

    private function withIdempotencyKey(
        CommercialPurchasedAddonDefinition $definition,
        string $idempotencyKey,
    ): CommercialPurchasedAddonDefinition {
        return new CommercialPurchasedAddonDefinition(
            $definition->type,
            $definition->subjectReference,
            $definition->commercialAccountReference,
            $definition->addonReference,
            $definition->addonVersion,
            $idempotencyKey,
            $definition->baseSubscription,
            $definition->independentServiceReference,
            $definition->acceptedTerms,
            $definition->effectiveFrom,
            $definition->effectiveUntil,
        );
    }

    private function withQuantity(
        CommercialPurchasedAddonDefinition $definition,
        int $quantity,
    ): CommercialPurchasedAddonDefinition {
        return new CommercialPurchasedAddonDefinition(
            $definition->type,
            $definition->subjectReference,
            $definition->commercialAccountReference,
            $definition->addonReference,
            $definition->addonVersion,
            $definition->idempotencyKey,
            $definition->baseSubscription,
            $definition->independentServiceReference,
            [...$definition->acceptedTerms, 'quantity' => $quantity],
            $definition->effectiveFrom,
            $definition->effectiveUntil,
        );
    }
}
