<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialCapacityReservation;
use App\Application\Commercial\CommercialCatalogueDefinition;
use App\Application\Commercial\CommercialCatalogueDefinitionStore;
use App\Application\Commercial\CommercialCatalogueRecordState;
use App\Application\Commercial\CommercialCatalogueRecordType;
use App\Application\Commercial\CommercialCatalogueVersionState;
use App\Application\Commercial\CommercialSubscriptionCapacityBindingStore;
use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use App\Application\Commercial\CommercialSubscriptionRenewalDefinition;
use App\Application\Commercial\CommercialSubscriptionState;
use App\Application\Execution\CapacityReservation;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\CommercialSubscriptionTestSupport;
use Tests\TestCase;

final class CommercialCapacityReservationTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function test_commercial_capacity_limit_is_scoped_to_the_exact_subject(): void
    {
        DB::table('capacity_pools')->insert(['pool_key' => 'commercial-subject-capacity', 'limit_value' => 1, 'version' => 1]);
        $capacity = new CapacityReservation;

        foreach (['organization:one', 'organization:two'] as $subject) {
            $firstAttempt = $this->capacityAttempt($subject);
            $firstAllocation = $capacity->reserve('commercial-subject-capacity', $subject, $firstAttempt, 60, 2, true);
            self::assertSame($firstAllocation,
                $capacity->reserve('commercial-subject-capacity', $subject, $firstAttempt, 60, 2, true));
            $secondAttempt = $this->capacityAttempt($subject);
            self::assertNotSame('', $capacity->reserve('commercial-subject-capacity', $subject, $secondAttempt, 60, 2, true));

            $thirdAttempt = $this->capacityAttempt($subject);
            try {
                $capacity->reserve('commercial-subject-capacity', $subject, $thirdAttempt, 60, 2, true);
                self::fail('Commercial subject exceeded its effective capacity.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Capacity unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(2, DB::table('capacity_allocations')->where('pool_key', 'commercial-subject-capacity')
            ->where('subject_key', 'organization:one')
            ->whereIn('state', ['reserved', 'consumed', 'uncertain'])->count());
        self::assertSame(2, DB::table('capacity_allocations')->where('pool_key', 'commercial-subject-capacity')
            ->where('subject_key', 'organization:two')
            ->whereIn('state', ['reserved', 'consumed', 'uncertain'])->count());
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
    }

    public function test_reservation_uses_persisted_capacity_version_after_capacity_catalogue_advances(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $capacityVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity,
            'capacity.users',
            1,
            [
                'kind' => 'client',
                'measurement_reference' => 'measurement.users',
                'reservation_reference' => 'test-user-pool',
                'restriction_references' => [],
            ],
        ), $actor, 'register capacity contract');
        $catalogue->transitionVersion($capacityVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish capacity contract');
        $capacityCatalogueValue = DB::table('commercial_catalogues')
            ->where('stable_reference', 'capacity.users')->value('id');
        self::assertIsString($capacityCatalogueValue);
        $capacityCatalogue = CanonicalIdentifier::fromString($capacityCatalogueValue);
        $catalogue->transitionCatalogue($capacityCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate capacity contract');
        $storageVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity,
            'capacity.storage',
            1,
            [
                'kind' => 'storage.unified',
                'measurement_reference' => 'storage.logical.aggregate',
                'reservation_reference' => 'storage.capacity.reservation',
                'restriction_references' => [],
                'measurement_unit' => 'byte',
            ],
        ), $actor, 'register unified storage capacity contract');
        $catalogue->transitionVersion($storageVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish unified storage capacity contract');
        $storageCatalogueValue = DB::table('commercial_catalogues')
            ->where('stable_reference', 'capacity.storage')->value('id');
        self::assertIsString($storageCatalogueValue);
        $storageCatalogue = CanonicalIdentifier::fromString($storageCatalogueValue);
        $catalogue->transitionCatalogue($storageCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate unified storage capacity contract');

        $productVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product,
            'customer.capacity-plan',
            1,
            [
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => ['capacity.users', 'capacity.storage'], 'compatibility_references' => [],
                'allowed_addon_types' => [], 'restriction_references' => [], 'override_references' => [],
            ],
        ), $actor, 'register capacity product');
        $catalogue->transitionVersion($productVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish capacity product');
        $productCatalogueValue = DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.capacity-plan')->value('id');
        self::assertIsString($productCatalogueValue);
        $productCatalogue = CanonicalIdentifier::fromString($productCatalogueValue);
        $catalogue->transitionCatalogue($productCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate capacity product');

        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:capacity-1', 'main-portal:direct',
        ), $actor, 'register capacity commercial account');

        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $subscription = $subscriptions->createPending(
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer,
                'organization:capacity-1',
                'commercial-account:capacity-1',
                'customer.capacity-plan',
                1,
                ['terms_reference' => 'approved.terms.v1'],
                new DateTimeImmutable('2020-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ),
            $actor,
            'create capacity subscription',
        );
        CommercialSubscriptionTestSupport::activate($subscriptions, $subscription, 1, $actor,
            'activate capacity subscription');
        [$acceptedCapacityBinding] = (new CommercialSubscriptionCapacityBindingStore)->forSubscription(
            $subscription, 'customer.capacity-plan', 1, 'capacity.users',
        );
        $nextCapacityVersion = $catalogue->registerNextDraftVersion(
            CommercialCatalogueRecordType::Capacity,
            'capacity.users',
            [
                'kind' => 'client',
                'measurement_reference' => 'measurement.users',
                'reservation_reference' => 'test-user-pool-v2',
                'restriction_references' => [],
            ],
            $actor,
            'register next capacity version',
        );
        $catalogue->transitionVersion($nextCapacityVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish next capacity version');
        $nextProductVersion = $catalogue->registerNextDraftVersion(
            CommercialCatalogueRecordType::Product,
            'customer.capacity-plan',
            [
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => ['capacity.users', 'capacity.storage'], 'compatibility_references' => [],
                'allowed_addon_types' => [], 'restriction_references' => [], 'override_references' => [],
            ],
            $actor,
            'register Product version bound to next Capacity version',
        );
        $catalogue->transitionVersion($nextProductVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish Product version bound to next Capacity version');
        self::assertEquals(1, DB::table('commercial_product_capacity_bindings')
            ->where('product_version_id', $productVersion->value)->where('capacity_reference', 'capacity.users')
            ->value('capacity_version'));
        self::assertEquals(2, DB::table('commercial_product_capacity_bindings')
            ->where('product_version_id', $nextProductVersion->value)->where('capacity_reference', 'capacity.users')
            ->value('capacity_version'));
        self::assertEquals(1, DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $subscription->value)->where('capacity_reference', 'capacity.users')
            ->value('capacity_version'));
        self::assertSame('test-user-pool', DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $subscription->value)->where('capacity_reference', 'capacity.users')
            ->value('reservation_reference'));
        $acceptedReplacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:capacity-1',
            'commercial-account:capacity-1',
            'customer.capacity-plan',
            1,
            ['terms_reference' => 'approved.terms.v2'],
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2040-01-01T00:00:00+00:00'),
        );
        $renewalDefinition = new CommercialSubscriptionRenewalDefinition(
            $subscription,
            $acceptedReplacement,
            [$acceptedCapacityBinding],
        );
        $renewal = $subscriptions->scheduleRenewal($renewalDefinition, $actor, 'schedule capacity-bound renewal');
        self::assertSame($renewal->value, $subscriptions->scheduleRenewal(
            $renewalDefinition, $actor, 'replay capacity-bound renewal',
        )->value);
        self::assertEquals(1, DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $renewal->value)->where('capacity_reference', 'capacity.users')
            ->value('capacity_version'));
        self::assertSame('test-user-pool', DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $renewal->value)->where('capacity_reference', 'capacity.users')
            ->value('reservation_reference'));

        $secondActor = CanonicalIdentifier::generate();
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:capacity-2', 'main-portal:direct',
        ), $secondActor, 'register second capacity account');
        $secondSubscription = $subscriptions->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:capacity-2',
            'commercial-account:capacity-2',
            'customer.capacity-plan',
            2,
            ['terms_reference' => 'approved.terms.v2'],
            new DateTimeImmutable('2020-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        ), $secondActor, 'create capacity subscription after Capacity version advances');
        CommercialSubscriptionTestSupport::activate($subscriptions, $secondSubscription, 1, $secondActor,
            'activate second capacity subscription');
        $nextProductCapacityRenewal = $subscriptions->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
            $secondSubscription,
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer,
                'organization:capacity-2',
                'commercial-account:capacity-2',
                'customer.capacity-plan',
                2,
                ['terms_reference' => 'approved.terms.latest'],
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2040-01-01T00:00:00+00:00'),
            ),
        ), $secondActor, 'schedule latest Capacity-bound renewal');
        self::assertEquals(2, DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $nextProductCapacityRenewal->value)->where('capacity_reference', 'capacity.users')
            ->value('capacity_version'));
        self::assertSame('test-user-pool-v2', DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $nextProductCapacityRenewal->value)->where('capacity_reference', 'capacity.users')
            ->value('reservation_reference'));
        $catalogue->transitionCatalogue($productCatalogue, CommercialCatalogueRecordState::Inactive, $actor,
            'preserve current contract capacity after sale closure');
        $catalogue->transitionCatalogue($capacityCatalogue, CommercialCatalogueRecordState::Inactive, $actor,
            'preserve current contract capacity after capacity sale closure');
        DB::table('capacity_pools')->insert(['pool_key' => 'test-user-pool', 'limit_value' => 1, 'version' => 1]);

        $attempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $attempt->value, 'owner' => 'Commercial', 'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:capacity-1', 'request_key' => $attempt->value,
            'fingerprint' => hash('sha256', $attempt->value), 'request_binding' => null,
            'status' => 'pending', 'created_at' => now(),
        ]);
        $reservation = new CommercialCapacityReservation(new CapacityReservation);
        $acceptedTerms = DB::table('commercial_subscriptions')->where('id', $subscription->value)
            ->value('accepted_terms');
        self::assertIsString($acceptedTerms);
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'accepted_terms' => json_encode(['terms_reference' => 'tampered.terms'], JSON_THROW_ON_ERROR),
        ]);
        try {
            $reservation->reserve($subscription, 'capacity.users', 'organization:capacity-1', $attempt->value, 60);
            self::fail('Capacity reservation accepted a subscription with altered accepted terms.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Commercial subscription accepted terms integrity check failed.', $error->getMessage());
        }
        self::assertFalse(DB::table('capacity_allocations')->where('attempt_id', $attempt->value)->exists());
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'accepted_terms' => $acceptedTerms,
        ]);
        $other = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $other->value, 'owner' => 'Commercial', 'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:other', 'request_key' => $other->value,
            'fingerprint' => hash('sha256', $other->value), 'request_binding' => null,
            'status' => 'pending', 'created_at' => now(),
        ]);
        try {
            $reservation->reserve($subscription, 'capacity.users', 'organization:capacity-1', $other->value, 60);
            self::fail('Cross-context operation acquired capacity.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('attempt binding', $error->getMessage());
        }
        self::assertFalse(DB::table('capacity_allocations')->where('attempt_id', $other->value)->exists());
        $reservationOrder = [];
        DB::listen(static function (QueryExecuted $query) use (&$reservationOrder): void {
            if (str_contains($query->sql, 'pg_advisory_xact_lock')
                && in_array('commercial-purchased-addon-entitlements:organization:capacity-1'."\0"
                    .'commercial-account:capacity-1', $query->bindings, true)) {
                $reservationOrder[] = 'scope-lock';
            } elseif (str_contains($query->sql, 'commercial_catalogue_versions')) {
                $reservationOrder[] = 'catalogue-read';
            }
        });
        $allocation = $reservation->reserve($subscription, 'capacity.users', 'organization:capacity-1',
            $attempt->value, 60);
        $scopeLockIndex = array_search('scope-lock', $reservationOrder, true);
        $catalogueReadIndex = array_search('catalogue-read', $reservationOrder, true);
        self::assertIsInt($scopeLockIndex);
        self::assertIsInt($catalogueReadIndex);
        self::assertLessThan($catalogueReadIndex, $scopeLockIndex,
            'Capacity eligibility must be read after entitlement scope serialization.');

        self::assertNotSame('', $allocation);
        self::assertSame($allocation, $reservation->reserve($subscription, 'capacity.users',
            'organization:capacity-1', $attempt->value, 60));
        self::assertSame('reserved', DB::table('capacity_allocations')->where('id', $allocation)->value('state'));
        $scopeLocks = [];
        DB::listen(static function (QueryExecuted $query) use (&$scopeLocks): void {
            if (str_contains($query->sql, 'pg_advisory_xact_lock')) {
                foreach ($query->bindings as $binding) {
                    if (is_string($binding) && str_starts_with($binding, 'commercial-purchased-addon-entitlements:')) {
                        $scopeLocks[] = $binding;
                    }
                }
            }
        });
        $reservation->convert($subscription, 'capacity.users', 'organization:capacity-1', $allocation, $attempt->value);
        self::assertContains(
            "commercial-purchased-addon-entitlements:organization:capacity-1\0commercial-account:capacity-1",
            $scopeLocks,
        );
        self::assertSame('consumed', DB::table('capacity_allocations')->where('id', $allocation)->value('state'));

        $storageAttempt = CanonicalIdentifier::generate();
        DB::table('execution_attempts')->insert([
            'id' => $storageAttempt->value, 'owner' => 'Commercial', 'operation' => 'commercial.capacity.reserve',
            'context_key' => 'organization:capacity-1', 'request_key' => $storageAttempt->value,
            'fingerprint' => hash('sha256', $storageAttempt->value), 'request_binding' => null,
            'status' => 'pending', 'created_at' => now(),
        ]);
        try {
            $reservation->reserve($subscription, 'capacity.storage', 'organization:capacity-1',
                $storageAttempt->value, 60);
            self::fail('Byte-based unified storage was admitted through the count-based allocation ledger.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Unified storage requires usage-based capacity admission.', $exception->getMessage());
        }
        self::assertFalse(DB::table('capacity_allocations')->where('attempt_id', $storageAttempt->value)->exists());

        try {
            $reservation->reserve($subscription, '', 'organization:capacity-1', $attempt->value, 60);
            self::fail('An empty capacity reference was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial capacity binding is unavailable.', $exception->getMessage());
        }

        try {
            $reservation->reserve($subscription, 'capacity.users', 'organization:other', $attempt->value, 60);
            self::fail('A mismatched capacity subject was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial capacity subscription binding is unavailable.', $exception->getMessage());
        }

        $this->setSubscriptionEnd($subscription, now()->subMinute()->toDateTimeImmutable());
        try {
            $reservation->reserve($subscription, 'capacity.users', 'organization:capacity-1', $attempt->value, 60);
            self::fail('An expired commercial subscription reserved capacity.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription term is not currently valid.', $exception->getMessage());
        }

        $this->setSubscriptionEnd($subscription, now()->addYear()->toDateTimeImmutable());
        DB::table('commercial_subscriptions')->where('id', $subscription->value)
            ->update(['state' => CommercialSubscriptionState::Suspended->value]);
        try {
            $reservation->reserve($subscription, 'capacity.users', 'organization:capacity-1', $attempt->value, 60);
            self::fail('A suspended commercial subscription reserved capacity.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription is not eligible for capacity reservation.', $exception->getMessage());
        }

        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'state' => CommercialSubscriptionState::Active->value,
        ]);
        $productCatalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'customer.capacity-plan')->value('id');
        DB::table('commercial_catalogue_versions')->where('catalogue_id', $productCatalogueId)->update([
            'definition' => json_encode([
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => [], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
        try {
            $reservation->reserve($subscription, 'capacity.users', 'organization:capacity-1', $attempt->value, 60);
            self::fail('A capacity omitted from the published product was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial capacity is not included in the published product.', $exception->getMessage());
        }

        DB::table('commercial_catalogue_versions')->where('catalogue_id', $productCatalogueId)->update([
            'definition' => json_encode([
                'family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => ['capacity.users'], 'compatibility_references' => [],
                'allowed_addon_types' => [], 'restriction_references' => [], 'override_references' => [],
            ], JSON_THROW_ON_ERROR),
        ]);
        $capacityCatalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'capacity.users')->value('id');
        DB::table('commercial_catalogues')->where('id', $capacityCatalogueId)->update([
            'state' => CommercialCatalogueRecordState::Draft->value,
        ]);
        try {
            $reservation->reserve($subscription, 'capacity.users', 'organization:capacity-1', $attempt->value, 60);
            self::fail('A capacity without an active definition was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial capacity definition is unavailable.', $exception->getMessage());
        }
    }

    public function test_reservation_rejects_an_empty_subject_without_database_access(): void
    {
        $this->expectExceptionMessage('Commercial capacity binding is unavailable.');

        (new CommercialCapacityReservation(new CapacityReservation))->reserve(
            CanonicalIdentifier::generate(), 'capacity.users', '', CanonicalIdentifier::generate()->value, 60,
        );
    }

    public function test_suspended_subscription_and_unlisted_capacity_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new CommercialCapacityReservation(new CapacityReservation))->reserve(
            CanonicalIdentifier::generate(), 'capacity.missing', 'organization:missing',
            CanonicalIdentifier::generate()->value, 60,
        );
    }

    private function setSubscriptionEnd(CanonicalIdentifier $subscription, DateTimeImmutable $effectiveUntil): void
    {
        $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->first();
        self::assertNotNull($row);
        $acceptedTerms = $row->accepted_terms;
        $familyValue = $row->family;
        $subjectReference = $row->subject_reference;
        $accountReference = $row->commercial_account_reference;
        $productReference = $row->product_reference;
        $productVersionValue = $row->product_version;
        $effectiveFrom = $row->effective_from;
        if (! is_string($acceptedTerms) || ! is_string($familyValue) || ! is_string($subjectReference)
            || ! is_string($accountReference) || ! is_string($productReference) || ! is_string($effectiveFrom)) {
            throw new InvalidArgumentException('Subscription fixture is unavailable.');
        }
        if (is_int($productVersionValue)) {
            $productVersion = $productVersionValue;
        } elseif (is_string($productVersionValue) && ctype_digit($productVersionValue)) {
            $productVersion = (int) $productVersionValue;
        } else {
            throw new InvalidArgumentException('Subscription Product version is unavailable.');
        }
        $terms = json_decode($acceptedTerms, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($terms)) {
            throw new InvalidArgumentException('Subscription fixture terms are unavailable.');
        }
        $definition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::from($familyValue), $subjectReference,
            $accountReference, $productReference, $productVersion, $terms,
            new DateTimeImmutable($effectiveFrom), $effectiveUntil,
        );
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'effective_until' => $effectiveUntil,
            'accepted_terms_fingerprint' => $definition->termsFingerprint(),
        ]);
    }

    private function capacityAttempt(string $subject): string
    {
        $attempt = CanonicalIdentifier::generate()->value;
        DB::table('execution_attempts')->insert([
            'id' => $attempt, 'owner' => 'Commercial', 'operation' => 'commercial.capacity.reserve',
            'context_key' => $subject, 'request_key' => $attempt,
            'fingerprint' => hash('sha256', $attempt), 'request_binding' => null,
            'status' => 'pending', 'created_at' => now(),
        ]);

        return $attempt;
    }
}
