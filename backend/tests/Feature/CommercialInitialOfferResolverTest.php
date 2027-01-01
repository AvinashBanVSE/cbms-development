<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\TemplateSelection;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialCapacityKind;
use App\Application\Commercial\CommercialCatalogueDefinition;
use App\Application\Commercial\CommercialCatalogueDefinitionStore;
use App\Application\Commercial\CommercialCatalogueRecordState;
use App\Application\Commercial\CommercialCatalogueRecordType;
use App\Application\Commercial\CommercialCatalogueVersionState;
use App\Application\Commercial\CommercialInitialOffer;
use App\Application\Commercial\CommercialInitialOfferAcceptanceBinding;
use App\Application\Commercial\CommercialInitialOfferAcceptanceEvidenceVerifier;
use App\Application\Commercial\CommercialInitialOfferDefinition;
use App\Application\Commercial\CommercialInitialOfferResolver;
use App\Application\Commercial\CommercialInitialProvisioning;
use App\Application\Commercial\CommercialOfferResolver;
use App\Application\Commercial\CommercialPolicyModel;
use App\Application\Commercial\CommercialProductDefinition;
use App\Application\Commercial\CommercialProviderAgreementDefinition;
use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use App\Application\Commercial\CommercialSubscriptionState;
use App\Application\Commercial\CommercialTrialEntitlementValidator;
use App\Application\Commercial\DatabaseCommercialInitialOfferAcceptanceEvidenceVerifier;
use App\Application\Execution\CapacityReservation;
use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationCapacity;
use App\Application\Provisioning\CreationOfferAcceptance;
use App\Application\Provisioning\CreationPlan;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier;
use Tests\Support\CommercialSubscriptionTestSupport;
use Tests\TestCase;

final class CommercialInitialOfferResolverTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    public function test_initial_offer_acceptance_is_part_of_creation_replay_binding(): void
    {
        $account = CanonicalIdentifier::generate();
        $actor = TrustedContext::fromVerifiedFacts($account, $account, 'main', CanonicalIdentifier::generate(), 'provisioning');
        $business = CanonicalIdentifier::generate();
        $profile = new TemplateSelection(CanonicalIdentifier::generate(), 1);
        $accountBinding = hash('sha256', 'initial-account-binding');
        $accepted = new CreationPlan($business, BusinessKind::Organization, null, null,
            $profile, accountBinding: $accountBinding,
            commercialAcceptance: new CreationOfferAcceptance('acceptance:one', 'activation:one'));
        $differentAcceptance = new CreationPlan($business, BusinessKind::Organization, null, null,
            $profile, accountBinding: $accountBinding,
            commercialAcceptance: new CreationOfferAcceptance('acceptance:two', 'activation:one'));
        $differentActivation = new CreationPlan($business, BusinessKind::Organization, null, null,
            $profile, accountBinding: $accountBinding,
            commercialAcceptance: new CreationOfferAcceptance('acceptance:one', 'activation:two'));

        self::assertNotSame($accepted->binding($actor), $differentAcceptance->binding($actor));
        self::assertNotSame($accepted->binding($actor), $differentActivation->binding($actor));
        self::assertSame([
            'acceptance_reference' => 'acceptance:one',
            'activation_evidence' => 'activation:one',
        ], $accepted->commercialAcceptance?->binding());

        $regularOffer = new CommercialInitialOffer(
            new CommercialSubscriptionDefinition(CommercialSubscriptionFamily::Customer, $business->value,
                'commercial-account:customer-1', 'customer.base', 1,
                ['terms_reference' => 'terms:accepted-regular'],
                new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2029-01-01T00:00:00Z')),
            CommercialSubscriptionState::Active, null, 'main-portal:direct',
            new CreationCapacity('users.fixture', null, null), 60, 'acceptance:one', 'activation:one',
        );
        try {
            new CreationPlan($business, BusinessKind::Organization, null, null,
                $profile, accountBinding: $accountBinding,
                commercialAcceptance: new CreationOfferAcceptance('acceptance:one', 'activation:one'),
                selectedRegularCommercialOffer: $regularOffer);
            self::fail('A regular plan without a resolved accepted offer was included in CreationPlan.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Selected regular commercial offer is unavailable.', $exception->getMessage());
        }
    }

    /** @var array<string,mixed>|null */
    private ?array $initialActivationEvidence = null;

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($operation === 'commercial_subscriptions.initial_activation') {
            $this->initialActivationEvidence = $after;
        }
    }

    public function test_resolves_one_active_published_trial_for_the_exact_onboarding_context(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $this->activateOffer($catalogue, $actor, 'initial.trial.customer.main', new DateTimeImmutable('2000-01-01T00:00:00Z'));
        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', CanonicalIdentifier::generate(), 'provisioning');
        $plan = new CreationPlan(CanonicalIdentifier::generate(), BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, hash('sha256', 'initial-account'));

        $offer = (new CommercialInitialOfferResolver)->configuredTrial(
            $trusted, $plan, 'acceptance:creation:one', 'activation:master-14.8',
        );

        self::assertSame(CommercialSubscriptionFamily::Customer, $offer->subscription->family);
        self::assertSame($plan->business->value, $offer->subscription->subjectReference);
        self::assertSame('customer.base', $offer->subscription->productReference);
        self::assertSame('users.fixture', $offer->capacity->user);
        self::assertNull($offer->capacity->providerCustomer);
        self::assertSame('initial.trial.customer.main', $offer->configurationReference);
        self::assertSame(1, $offer->configurationVersion);
        self::assertSame('acceptance:creation:one', $offer->acceptanceReference);
        self::assertSame('activation:master-14.8', $offer->activationEvidence);
        self::assertNotNull($offer->subscription->effectiveUntil);
        self::assertSame(2592000, $offer->subscription->effectiveUntil->getTimestamp()
            - $offer->subscription->effectiveFrom->getTimestamp());
    }

    public function test_expired_configuration_is_not_selected_and_a_selected_provider_does_not_fall_back_to_direct(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $this->activateOffer($catalogue, $actor, 'initial.trial.customer.expired',
            new DateTimeImmutable('2000-01-01T00:00:00Z'), new DateTimeImmutable('2001-01-01T00:00:00Z'));
        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', CanonicalIdentifier::generate(), 'provisioning');
        $business = CanonicalIdentifier::generate();
        $plan = new CreationPlan($business, BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, hash('sha256', 'initial-account'));

        try {
            (new CommercialInitialOfferResolver)->configuredTrial($trusted, $plan,
                'acceptance:creation:one', 'activation:master-14.8');
            self::fail('An expired initial Trial configuration was selected.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Configured initial Trial is missing or ambiguous.', $error->getMessage());
        }

        $planWithProvider = new CreationPlan($business, BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, hash('sha256', 'initial-account'),
            CanonicalIdentifier::generate());
        try {
            (new CommercialInitialOfferResolver)->configuredTrial($trusted, $planWithProvider,
                'acceptance:creation:two', 'activation:master-14.8');
            self::fail('A direct Main offer was substituted for a selected Provider context.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Configured initial Trial is missing or ambiguous.', $error->getMessage());
        }
    }

    public function test_activation_rejects_overlapping_offers_for_one_family_and_provider_context(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $this->activateOffer($catalogue, $actor, 'initial.trial.customer.first', new DateTimeImmutable('2000-01-01T00:00:00Z'));
        $second = $this->registerOffer($catalogue, $actor, 'initial.trial.customer.second',
            new DateTimeImmutable('2000-01-01T00:00:00Z'));

        $this->expectExceptionMessage('Active initial Trial offerings cannot overlap in one commercial context.');
        $catalogue->transitionCatalogue($second, CommercialCatalogueRecordState::Active, $actor,
            'reject overlapping initial Trial context');
    }

    public function test_publishing_rejects_a_trial_entitlement_outside_the_exact_product(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $offer = new CommercialInitialOfferDefinition(
            CommercialSubscriptionFamily::Customer, null, 'commercial-account:initial-customer', 'main-portal:direct',
            'product.initial.customer', 1,
            ['terms_reference' => 'approved.initial.trial.v1', 'trial_entitlement_references' => ['entitlement.unlisted']],
            2592000, 'users.fixture', null, 60, new DateTimeImmutable('2000-01-01T00:00:00Z'), null,
        );
        $version = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::InitialOffer, 'initial.trial.customer.invalid', 1, $offer->toArray(),
        ), $actor, 'register initial Trial with unsupported entitlement');

        $this->expectExceptionMessage('Commercial Trial entitlement is not included in the published product.');
        $catalogue->transitionVersion($version, 1, CommercialCatalogueVersionState::Published,
            $actor, 'reject Trial entitlement outside product');
    }

    public function test_initial_offer_publication_resolves_the_product_module_dependency_closure(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor, withModule: true);

        $offer = $this->registerOffer($catalogue, $actor, 'initial.trial.customer.module-closure',
            new DateTimeImmutable('2000-01-01T00:00:00Z'));

        self::assertSame(CommercialCatalogueVersionState::Published->value,
            DB::table('commercial_catalogue_versions')->where('catalogue_id', $offer->value)->value('state'));
    }

    public function test_initial_offer_publication_uses_the_product_pinned_capacity_version(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $nextCapacity = $catalogue->registerNextDraftVersion(
            CommercialCatalogueRecordType::Capacity,
            'capacity.initial.users',
            ['kind' => 'client', 'measurement_reference' => 'measurement.initial.users',
                'reservation_reference' => 'users.next-version', 'restriction_references' => []],
            $actor,
            'register next initial user Capacity version',
        );
        $catalogue->transitionVersion($nextCapacity, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish next initial user Capacity version');

        $offer = $this->registerOffer($catalogue, $actor, 'initial.trial.customer.product-capacity-pin',
            new DateTimeImmutable('2000-01-01T00:00:00Z'));

        self::assertSame(CommercialCatalogueVersionState::Published->value,
            DB::table('commercial_catalogue_versions')->where('catalogue_id', $offer->value)->value('state'));
    }

    public function test_trial_offer_validation_uses_the_product_pinned_entitlement_version(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor, withEntitlement: true);
        $nextEntitlement = $catalogue->registerNextDraftVersion(
            CommercialCatalogueRecordType::Entitlement,
            'entitlement.initial.trial',
            ['value_type' => 'integer', 'unit' => 'unit.users', 'context' => 'context.customer',
                'composition' => 'additive', 'configured_value' => ['state' => 'finite', 'value' => 10]],
            $actor,
            'register next Trial Entitlement version',
        );
        $catalogue->transitionVersion($nextEntitlement, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish next Trial Entitlement version');

        $offer = $this->registerOffer($catalogue, $actor, 'initial.trial.customer.entitlement-pin',
            new DateTimeImmutable('2000-01-01T00:00:00Z'), entitlementReferences: ['entitlement.initial.trial']);

        $productVersionId = DB::table('commercial_catalogues as catalogues')
            ->join('commercial_catalogue_versions as versions', 'versions.catalogue_id', '=', 'catalogues.id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', 'product.initial.customer')
            ->where('versions.version', 1)->value('versions.id');
        self::assertIsString($productVersionId);
        self::assertSame(1, (int) DB::table('commercial_product_entitlement_bindings')
            ->where('product_version_id', $productVersionId)
            ->where('entitlement_reference', 'entitlement.initial.trial')->value('entitlement_version'));
        self::assertSame(CommercialCatalogueVersionState::Published->value,
            DB::table('commercial_catalogue_versions')->where('catalogue_id', $offer->value)->value('state'));

        try {
            (new CommercialTrialEntitlementValidator)->assertEligible(
                ['trial_entitlement_references' => ['entitlement.initial.trial']],
                new CommercialProductDefinition(CommercialSubscriptionFamily::Customer, [],
                    ['entitlement.initial.trial'], [], [], [], [], []),
                CanonicalIdentifier::generate()->value,
            );
            self::fail('Trial entitlement validation accepted a Product version without its immutable binding.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial Trial Entitlement binding is unavailable.', $exception->getMessage());
        }
    }

    public function test_configured_trial_is_established_before_the_first_user_reservation(): void
    {
        self::assertInstanceOf(DatabaseCommercialInitialOfferAcceptanceEvidenceVerifier::class,
            app(CommercialInitialOfferAcceptanceEvidenceVerifier::class));
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $this->activateOffer($catalogue, $actor, 'initial.trial.customer.atomic', new DateTimeImmutable('2000-01-01T00:00:00Z'));
        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', CanonicalIdentifier::generate(), 'provisioning');
        $business = CanonicalIdentifier::generate();
        $accountBinding = hash('sha256', 'initial-account-binding');
        $plan = new CreationPlan($business, BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, $accountBinding,
            commercialAcceptance: new CreationOfferAcceptance('acceptance:creation:atomic', 'activation:master-14.8'));
        DB::table('capacity_pools')->insert(['pool_key' => 'users.fixture', 'limit_value' => 1, 'version' => 1]);
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Fixture', 'legal_form' => 'Company',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Fixture', 'legal_identity_id' => $legal->value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_entities')->insert([
            'id' => $business->value, 'kind' => 'organization', 'professional_identity_id' => $professional->value,
            'state' => 'Draft', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('service_provider_relationships')->insert([
            'organization_id' => $business->value, 'provider_kind' => 'main', 'version' => 1,
            'effective_at' => DB::raw('clock_timestamp()'),
        ]);
        $attempt = CanonicalIdentifier::generate()->value;
        DB::table('execution_attempts')->insert([
            'id' => $attempt, 'owner' => 'business-identity', 'operation' => $plan->operation(),
            'context_key' => $trusted->context->value, 'request_key' => $attempt, 'status' => 'pending',
            'request_binding' => $plan->binding($trusted), 'fingerprint' => hash('sha256', $attempt), 'created_at' => now(),
        ]);

        $provisioning = new CommercialInitialProvisioning(
            $this, new CapacityReservation, new AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier,
        );
        try {
            DB::transaction(fn () => $provisioning->establishConfiguredTrial(
                $trusted, $plan, $attempt, "reject malformed reason \xC3\x28",
            ));
            self::fail('Malformed UTF-8 was accepted as an initial commercial provisioning reason.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Initial commercial provisioning reason is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->count());
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $attempt)->count());
        $capacity = DB::transaction(function () use ($provisioning, $trusted, $plan, $attempt): CreationCapacity {
            $capacity = $provisioning->establishConfiguredTrial(
                $trusted, $plan, $attempt, 'establish configured onboarding Trial',
            );
            $provisioning->assertEstablished($trusted, $plan, $plan->business, $attempt, $capacity);

            return $capacity;
        });

        self::assertSame('trial', DB::table('commercial_subscriptions')->where('subject_reference', $business->value)
            ->value('state'));
        self::assertSame($accountBinding, DB::table('capacity_allocations')->where('attempt_id', $attempt)
            ->where('state', 'reserved')->value('subject_key'));
        self::assertSame('initial.trial.customer.atomic', $this->initialActivationEvidence['configuration'] ?? null);
        self::assertSame(1, $this->initialActivationEvidence['configuration_version'] ?? null);
        self::assertNotNull($capacity->initialCommercialReceipt);
        $acceptanceBinding = $capacity->initialCommercialReceipt->acceptanceBinding;
        (new DatabaseCommercialInitialOfferAcceptanceEvidenceVerifier)->verifyAcceptance($acceptanceBinding);
        (new CommercialInitialOfferAcceptanceStore($this))->record(
            $acceptanceBinding, 'establish configured onboarding Trial',
        );
        self::assertSame(1, DB::table('commercial_initial_offer_acceptances')
            ->where('attempt_reference', $attempt)->count());
        self::assertDatabaseHas('commercial_initial_offer_acceptances', [
            'attempt_reference' => $attempt,
            'acceptance_reference' => 'acceptance:creation:atomic',
            'actor_reference' => $trusted->actor->value,
        ]);
        $changedCreator = TrustedContext::fromVerifiedFacts(
            $trusted->actor, $trusted->account, 'provider', $trusted->context, 'provisioning',
        );
        try {
            (new DatabaseCommercialInitialOfferAcceptanceEvidenceVerifier)->verifyAcceptance(
                new CommercialInitialOfferAcceptanceBinding(
                    $attempt, $changedCreator, $plan, $acceptanceBinding->offer, $acceptanceBinding->capacityBindings,
                ),
            );
            self::fail('Initial commercial acceptance was reused by a changed trusted creator.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Initial commercial acceptance evidence is unavailable.', $exception->getMessage());
        }
        try {
            DB::transaction(fn () => $provisioning->assertEstablished(
                $changedCreator, $plan, $business, $attempt, $capacity,
            ));
            self::fail('Commercial completion accepted a creator context with a changed actor kind.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Initial commercial completion binding is unavailable.', $exception->getMessage());
        }
        try {
            DB::transaction(fn () => $provisioning->assertEstablished($trusted, $plan, $business,
                CanonicalIdentifier::generate()->value, $capacity));
            self::fail('A commercial completion receipt was reused for a different creation attempt.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Initial commercial completion binding is unavailable.', $exception->getMessage());
        }
        $subscriptionId = $capacity->initialCommercialReceipt->subscription->value;
        DB::table('commercial_subscriptions')->where('id', $subscriptionId)
            ->update(['accepted_terms' => '{"terms_reference":"altered.after.acceptance"}']);
        try {
            DB::transaction(fn () => $provisioning->assertEstablished($trusted, $plan, $business, $attempt, $capacity));
            self::fail('Commercial completion accepted altered persisted subscription terms.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Exact initial commercial Subscription is unavailable.', $exception->getMessage());
        }
    }

    public function test_selected_regular_offer_is_established_before_the_first_user_reservation(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $priceBook = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::PriceBook, 'price.initial.regular', 1,
            ['product_reference' => 'product.initial.customer', 'product_version' => 1,
                'commercial_context_reference' => 'main-portal:direct', 'prices' => [[
                    'price_reference' => 'price.initial.regular.v1', 'currency' => 'INR', 'amount_minor' => 1500,
                    'billing_interval_reference' => 'monthly', 'eligibility_reference' => 'customer.standard',
                    'valid_from' => '2028-01-01T00:00:00+00:00', 'valid_until' => '2030-01-01T00:00:00+00:00',
                ]]],
        ), $actor, 'register regular initial price');
        $catalogue->transitionVersion($priceBook, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish regular initial price');
        $priceCatalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'price.initial.regular')->value('id');
        self::assertIsString($priceCatalogueId);
        $priceCatalogue = CanonicalIdentifier::fromString($priceCatalogueId);
        $catalogue->transitionCatalogue($priceCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate regular initial price');
        $agreement = new CommercialProviderAgreementDefinition(
            'provider.main', CommercialPolicyModel::DirectSales, ['product.initial.customer'],
            ['terms.initial.regular.v1'], 'main-portal:seller', 'main-portal:issuer', 'main-portal:collector',
            'main-portal:beneficiary', 'INR', new DateTimeImmutable('2028-01-01T00:00:00Z'),
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $agreementVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::ProviderAgreement, 'agreement.initial.regular', 1, $agreement->toArray(),
        ), $actor, 'register regular initial agreement');
        $catalogue->transitionVersion($agreementVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish regular initial agreement');
        $agreementCatalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'agreement.initial.regular')->value('id');
        self::assertIsString($agreementCatalogueId);
        $agreementCatalogue = CanonicalIdentifier::fromString($agreementCatalogueId);
        $catalogue->transitionCatalogue($agreementCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate regular initial agreement');
        $policyVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::CommercialPolicy, 'policy.initial.regular', 1,
            ['model' => CommercialPolicyModel::DirectSales->value,
                'product_references' => ['product.initial.customer'],
                'provider_agreement_references' => ['agreement.initial.regular'],
                'eligibility_references' => ['customer.standard'],
                'term_references' => ['terms.initial.regular.v1']],
        ), $actor, 'register regular initial policy');
        $catalogue->transitionVersion($policyVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish regular initial policy');
        $policyCatalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'policy.initial.regular')->value('id');
        self::assertIsString($policyCatalogueId);
        $policyCatalogue = CanonicalIdentifier::fromString($policyCatalogueId);
        $catalogue->transitionCatalogue($policyCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate regular initial policy');
        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', CanonicalIdentifier::generate(), 'provisioning');
        $business = CanonicalIdentifier::generate();
        $accountBinding = hash('sha256', 'initial-account-binding-regular');
        $acceptance = new CreationOfferAcceptance('acceptance:regular-initial', 'activation:regular-initial');
        $selection = (new CommercialOfferResolver)->resolve('provider.main', 'product.initial.customer', 1,
            'main-portal:direct', 'customer.standard', 'terms.initial.regular.v1',
            new DateTimeImmutable('2028-06-01T00:00:00Z'));
        $peerName = 'commercial_offer_peer';
        config(['database.connections.'.$peerName => config('database.connections.pgsql')]);
        $peer = DB::connection($peerName);
        $peer->beginTransaction();
        try {
            $peer->statement("SET LOCAL lock_timeout = '150ms'");
            try {
                $peer->table('commercial_catalogues')->where('id', $policyCatalogueId)->update(['state' => 'inactive']);
                self::fail('A concurrently deactivated policy was not blocked by regular offer resolution.');
            } catch (QueryException $error) {
                self::assertStringContainsString('lock timeout', strtolower($error->getMessage()));
            }
        } finally {
            if ($peer->transactionLevel() > 0) {
                $peer->rollBack();
            }
            DB::purge($peerName);
        }
        $offer = new CommercialInitialOffer(
            new CommercialSubscriptionDefinition(CommercialSubscriptionFamily::Customer, $business->value,
                'commercial-account:initial-customer', 'product.initial.customer', 1,
                $selection->snapshot(),
                new DateTimeImmutable('2028-05-01T00:00:00Z'), new DateTimeImmutable('2029-05-01T00:00:00Z')),
            CommercialSubscriptionState::Active, null, 'main-portal:direct',
            new CreationCapacity('users.fixture', null, null), 60,
            $acceptance->acceptanceReference, $acceptance->activationEvidence,
            regularOfferSelection: $selection,
        );
        $plan = new CreationPlan($business, BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, $accountBinding,
            commercialAcceptance: $acceptance, selectedRegularCommercialOffer: $offer);
        DB::table('capacity_pools')->insert(['pool_key' => 'users.fixture', 'limit_value' => 1, 'version' => 1]);
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Fixture', 'legal_form' => 'Company',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Fixture', 'legal_identity_id' => $legal->value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_entities')->insert([
            'id' => $business->value, 'kind' => 'organization', 'professional_identity_id' => $professional->value,
            'state' => 'Draft', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('service_provider_relationships')->insert([
            'organization_id' => $business->value, 'provider_kind' => 'main', 'version' => 1,
            'effective_at' => DB::raw('clock_timestamp()'),
        ]);
        $attempt = CanonicalIdentifier::generate()->value;
        DB::table('execution_attempts')->insert([
            'id' => $attempt, 'owner' => 'business-identity', 'operation' => $plan->operation(),
            'context_key' => $trusted->context->value, 'request_key' => $attempt, 'status' => 'pending',
            'request_binding' => $plan->binding($trusted), 'fingerprint' => hash('sha256', $attempt), 'created_at' => now(),
        ]);

        $acceptanceVerifier = new AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier;
        $catalogue->transitionCatalogue($policyCatalogue, CommercialCatalogueRecordState::Inactive, $actor,
            'reject stale regular offer before onboarding');
        try {
            DB::transaction(fn () => (new CommercialInitialProvisioning(
                $this, new CapacityReservation, $acceptanceVerifier,
            ))->establish($trusted, $plan, $attempt, $offer, [], 'reject stale selected regular Plan'));
            self::fail('Onboarding established a regular offer after its policy became inactive.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Commercial policy is missing or conflicting.', $error->getMessage());
        }
        self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->exists());
        self::assertFalse(DB::table('capacity_allocations')->where('attempt_id', $attempt)->exists());
        self::assertCount(0, $acceptanceVerifier->bindings);

        $catalogue->transitionCatalogue($policyCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'restore the accepted regular policy for onboarding');
        $userCapacityId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'capacity.initial.users')->value('id');
        self::assertIsString($userCapacityId);
        $userCapacityCatalogue = CanonicalIdentifier::fromString($userCapacityId);
        $catalogue->transitionCatalogue($userCapacityCatalogue, CommercialCatalogueRecordState::Inactive, $actor,
            'reject onboarding against inactive first-user capacity');
        try {
            DB::transaction(fn () => (new CommercialInitialProvisioning(
                $this, new CapacityReservation, $acceptanceVerifier,
            ))->establish($trusted, $plan, $attempt, $offer, [], 'reject inactive first-user capacity'));
            self::fail('Onboarding reserved capacity from an inactive Capacity definition.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Initial commercial capacity is not uniquely included in the published product.',
                $error->getMessage());
        }
        self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->exists());
        self::assertFalse(DB::table('capacity_allocations')->where('attempt_id', $attempt)->exists());
        self::assertCount(0, $acceptanceVerifier->bindings);

        $catalogue->transitionCatalogue($userCapacityCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'restore first-user Capacity for onboarding');
        $provisioning = new CommercialInitialProvisioning(
            $this, new CapacityReservation, $acceptanceVerifier,
        );
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:initial-customer-alternate', 'main-portal:direct',
        ), $actor, 'register alternate account for offer binding regression');
        $substitutedDefinition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, $business->value,
            'commercial-account:initial-customer-alternate', 'product.initial.customer', 1,
            $selection->snapshot(), new DateTimeImmutable('2028-05-01T00:00:00Z'),
            new DateTimeImmutable('2029-05-01T00:00:00Z'),
        );
        $substitutedOffer = new CommercialInitialOffer(
            $substitutedDefinition, CommercialSubscriptionState::Active, null, 'main-portal:direct',
            new CreationCapacity('users.fixture', null, null), 60,
            $acceptance->acceptanceReference, $acceptance->activationEvidence,
            regularOfferSelection: $selection,
        );
        try {
            DB::transaction(fn () => $provisioning->establish($trusted, $plan, $attempt,
                $substitutedOffer, [], 'reject offer substitution to another Commercial Account'));
            self::fail('Initial provisioning accepted an offer other than the one bound to CreationPlan.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Initial selected commercial offer binding is unavailable.', $error->getMessage());
        }
        self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->exists());
        self::assertFalse(DB::table('capacity_allocations')->where('attempt_id', $attempt)->exists());
        self::assertCount(0, $acceptanceVerifier->bindings);
        $capacity = DB::transaction(function () use ($provisioning, $trusted, $plan, $attempt, $offer): CreationCapacity {
            $capacity = $provisioning->establish($trusted, $plan, $attempt, $offer, [],
                'establish selected regular Plan before first account');
            $provisioning->assertEstablished($trusted, $plan, $plan->business, $attempt, $capacity);

            return $capacity;
        });

        self::assertSame('active', DB::table('commercial_subscriptions')->where('subject_reference', $business->value)
            ->value('state'));
        self::assertSame($accountBinding, DB::table('capacity_allocations')->where('attempt_id', $attempt)
            ->where('state', 'reserved')->value('subject_key'));
        self::assertSame('active', $acceptanceVerifier->bindings[0]['activation_state']);
        self::assertSame($selection->snapshot(), $acceptanceVerifier->bindings[0]['regular_offer']);
        self::assertCount(1, $acceptanceVerifier->activationBindings);
        self::assertSame($business->value, $acceptanceVerifier->activationBindings[0]['subject_reference']);
        self::assertSame($selection->snapshot()['accepted_terms_fingerprint'],
            $acceptanceVerifier->activationBindings[0]['accepted_terms_fingerprint']);
        self::assertSame('acceptance:regular-initial',
            $acceptanceVerifier->activationBindings[0]['activation_condition_reference']);
        self::assertSame('activation:regular-initial', $acceptanceVerifier->activationBindings[0]['evidence_reference']);
        self::assertSame($offer->binding(), $plan->selectedRegularCommercialOffer?->binding());
        self::assertNotNull($capacity->initialCommercialReceipt);
    }

    public function test_unit_creation_reserves_the_parent_subscription_business_unit_pool_without_a_unit_subscription(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $userCapacity = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity, 'capacity.initial.users', 2,
            ['kind' => CommercialCapacityKind::Client->value,
                'measurement_reference' => 'measurement.initial.users',
                'reservation_reference' => 'users.fixture', 'restriction_references' => [], 'reservation_seconds' => 60],
        ), $actor, 'configure finite initial User reservation validity');
        $catalogue->transitionVersion($userCapacity, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish finite initial User reservation validity');
        $businessUnitCapacity = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity, 'capacity.initial.business-units', 1,
            ['kind' => CommercialCapacityKind::BusinessUnit->value,
                'measurement_reference' => 'measurement.initial.business-units',
                'reservation_reference' => 'units.fixture', 'restriction_references' => []],
        ), $actor, 'register combined Business Unit capacity');
        $catalogue->transitionVersion($businessUnitCapacity, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish combined Business Unit capacity');
        $businessUnitCapacityId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'capacity.initial.business-units')->value('id');
        self::assertIsString($businessUnitCapacityId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($businessUnitCapacityId),
            CommercialCatalogueRecordState::Active, $actor, 'activate combined Business Unit capacity');
        $productVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'product.initial.customer', 2,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => ['capacity.initial.users', 'capacity.initial.business-units'],
                'compatibility_references' => [], 'allowed_addon_types' => [], 'restriction_references' => [],
                'override_references' => []],
        ), $actor, 'register Customer Product with combined Business Unit capacity');
        $catalogue->transitionVersion($productVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish Customer Product with combined Business Unit capacity');
        DB::table('capacity_pools')->insert([
            ['pool_key' => 'users.fixture', 'limit_value' => 1, 'version' => 1],
            ['pool_key' => 'units.fixture', 'limit_value' => 1, 'version' => 1],
        ]);

        $parent = CanonicalIdentifier::generate();
        $parentLegal = CanonicalIdentifier::generate();
        $parentProfessional = CanonicalIdentifier::generate();
        DB::table('business_legal_identities')->insert([
            'id' => $parentLegal->value, 'legal_name' => 'Parent Fixture', 'legal_form' => 'Company',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $parentProfessional->value, 'trading_name' => 'Parent Fixture',
            'legal_identity_id' => $parentLegal->value, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_entities')->insert([
            'id' => $parent->value, 'kind' => 'organization', 'professional_identity_id' => $parentProfessional->value,
            'state' => 'Active', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $parentSubscription = $subscriptions->createPending(
            new CommercialSubscriptionDefinition(CommercialSubscriptionFamily::Customer, $parent->value,
                'commercial-account:initial-customer', 'product.initial.customer', 2,
                ['terms_reference' => 'terms:parent-customer'],
                new DateTimeImmutable('2028-05-01T00:00:00Z'), new DateTimeImmutable('2029-05-01T00:00:00Z')),
            $actor, 'create parent Customer subscription');
        CommercialSubscriptionTestSupport::activate($subscriptions, $parentSubscription, 1, $actor,
            'activate parent Customer subscription');

        $unit = CanonicalIdentifier::generate();
        $unitLegal = CanonicalIdentifier::generate();
        $unitProfessional = CanonicalIdentifier::generate();
        DB::table('business_legal_identities')->insert([
            'id' => $unitLegal->value, 'legal_name' => 'Unit Fixture', 'legal_form' => 'Company',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $unitProfessional->value, 'trading_name' => 'Unit Fixture',
            'legal_identity_id' => $unitLegal->value, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_entities')->insert([
            'id' => $unit->value, 'kind' => 'distributor', 'parent_organization_id' => $parent->value,
            'professional_identity_id' => $unitProfessional->value, 'state' => 'Draft', 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $accountBinding = hash('sha256', 'initial-unit-account-binding');
        $profile = new TemplateSelection(CanonicalIdentifier::generate(), 1);
        $plan = new CreationPlan($unit, BusinessKind::Distributor, $parent, null, $profile,
            accountBinding: $accountBinding);
        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'organization', $parent, 'provisioning');
        $attempt = CanonicalIdentifier::generate()->value;
        DB::table('execution_attempts')->insert([
            'id' => $attempt, 'owner' => 'business-identity', 'operation' => $plan->operation(),
            'context_key' => $parent->value, 'request_key' => $attempt, 'status' => 'pending',
            'request_binding' => $plan->binding($trusted), 'fingerprint' => hash('sha256', $attempt), 'created_at' => now(),
        ]);

        $provisioning = new CommercialInitialProvisioning($this, new CapacityReservation);
        try {
            DB::transaction(fn () => $provisioning->reserveExistingBusinessUnitCapacity(
                $trusted, $plan, $attempt, 'reject Business Unit reservation without configured validity',
            ));
            self::fail('Business Unit capacity reservation accepted without finite validity.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Business Unit capacity reservation validity is unavailable.', $exception->getMessage());
        }
        self::assertFalse(DB::table('capacity_allocations')->where('attempt_id', $attempt)->exists());

        $validBusinessUnitCapacity = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity, 'capacity.initial.business-units', 2,
            ['kind' => CommercialCapacityKind::BusinessUnit->value,
                'measurement_reference' => 'measurement.initial.business-units',
                'reservation_reference' => 'units.fixture', 'restriction_references' => [], 'reservation_seconds' => 60],
        ), $actor, 'configure finite Business Unit reservation validity');
        $catalogue->transitionVersion($validBusinessUnitCapacity, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish finite Business Unit reservation validity');
        $capacity = DB::transaction(fn () => $provisioning->reserveExistingBusinessUnitCapacity(
            $trusted, $plan, $attempt, 'reserve existing Customer Business Unit capacity',
        ));

        self::assertSame('users.fixture', $capacity->user);
        self::assertSame('units.fixture', $capacity->businessUnit);
        self::assertSame($unit->value, DB::table('capacity_allocations')->where('attempt_id', $attempt)
            ->where('pool_key', 'units.fixture')->where('state', 'reserved')->value('subject_key'));
        self::assertSame($accountBinding, DB::table('capacity_allocations')->where('attempt_id', $attempt)
            ->where('pool_key', 'users.fixture')->where('state', 'reserved')->value('subject_key'));
        self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $unit->value)->exists());
    }

    public function test_indirect_customer_capacity_uses_provider_subscription_product_and_rolls_back_atomically(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $provider = CanonicalIdentifier::generate();
        $providerCapacity = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity, 'capacity.provider.customers', 1,
            ['kind' => 'client', 'measurement_reference' => 'measurement.provider.customers',
                'reservation_reference' => 'providers.customers.fixture', 'restriction_references' => []],
        ), $actor, 'register Provider customer capacity');
        $catalogue->transitionVersion($providerCapacity, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish Provider customer capacity');
        $providerCapacityId = DB::table('commercial_catalogues')->where('stable_reference', 'capacity.provider.customers')
            ->value('id');
        self::assertIsString($providerCapacityId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($providerCapacityId),
            CommercialCatalogueRecordState::Active, $actor, 'activate Provider customer capacity');
        $providerProduct = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'product.initial.provider', 1,
            ['family' => 'service_provider', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => ['capacity.provider.customers'], 'compatibility_references' => [],
                'allowed_addon_types' => [], 'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register Provider capacity Product');
        $catalogue->transitionVersion($providerProduct, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish Provider capacity Product');
        $providerProductId = DB::table('commercial_catalogues')->where('stable_reference', 'product.initial.provider')
            ->value('id');
        self::assertIsString($providerProductId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($providerProductId),
            CommercialCatalogueRecordState::Active, $actor, 'activate Provider capacity Product');
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:provider-capacity', 'main-portal:direct',
        ), $actor, 'register Provider commercial account');
        $subscriptions = CommercialSubscriptionTestSupport::store($this);
        $providerSubscription = $subscriptions->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::ServiceProvider, $provider->value, 'commercial-account:provider-capacity',
            'product.initial.provider', 1, ['terms_reference' => 'provider.capacity.fixture'],
            new DateTimeImmutable('2020-01-01T00:00:00Z'), new DateTimeImmutable('2030-01-01T00:00:00Z'),
        ), $actor, 'create Provider capacity Subscription');
        CommercialSubscriptionTestSupport::activate($subscriptions, $providerSubscription, 1, $actor,
            'activate Provider capacity Subscription');
        $agreement = new CommercialProviderAgreementDefinition(
            $provider->value, CommercialPolicyModel::DirectSales, ['product.initial.customer'],
            ['provider.customer.unapproved.trial'], 'portal.seller', 'portal.issuer', 'portal.collector',
            'provider.beneficiary', 'INR', new DateTimeImmutable('2000-01-01T00:00:00Z'),
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $agreementVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::ProviderAgreement, 'agreement.provider.initial.unapproved', 1,
            $agreement->toArray(),
        ), $actor, 'register Provider agreement without initial Trial terms');
        $catalogue->transitionVersion($agreementVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish Provider agreement without initial Trial terms');
        $agreementId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'agreement.provider.initial.unapproved')->value('id');
        self::assertIsString($agreementId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($agreementId),
            CommercialCatalogueRecordState::Active, $actor, 'activate Provider agreement without initial Trial terms');
        DB::table('capacity_pools')->insert([
            ['pool_key' => 'users.fixture', 'limit_value' => 1, 'version' => 1],
            ['pool_key' => 'providers.customers.fixture', 'limit_value' => 0, 'version' => 1],
        ]);

        $configured = new CommercialInitialOfferDefinition(CommercialSubscriptionFamily::Customer, $provider->value,
            'commercial-account:initial-customer', 'main-portal:direct', 'product.initial.customer', 1,
            ['terms_reference' => 'provider.customer.initial.trial', 'trial_entitlement_references' => []],
            2592000, 'users.fixture', 'providers.customers.fixture', 60,
            new DateTimeImmutable('2000-01-01T00:00:00Z'), null);
        $offerVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::InitialOffer, 'initial.trial.customer.provider', 1, $configured->toArray(),
        ), $actor, 'register Provider customer initial Trial');
        $catalogue->transitionVersion($offerVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish Provider customer initial Trial');
        $offerId = DB::table('commercial_catalogues')->where('stable_reference', 'initial.trial.customer.provider')
            ->value('id');
        self::assertIsString($offerId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($offerId),
            CommercialCatalogueRecordState::Active, $actor, 'activate Provider customer initial Trial');

        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', CanonicalIdentifier::generate(), 'provisioning');
        $business = CanonicalIdentifier::generate();
        $plan = new CreationPlan($business, BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, hash('sha256', 'provider-customer-initial'),
            $provider, new CreationOfferAcceptance('acceptance:provider-customer', 'activation:provider-capacity'));
        try {
            DB::transaction(fn () => (new CommercialInitialOfferResolver)->configuredTrial(
                $trusted, $plan, 'acceptance:provider-customer', 'activation:provider-capacity',
            ));
            self::fail('A Provider initial Trial outside the active Provider Agreement was selected.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Configured initial Trial terms are outside the current Provider agreement.', $exception->getMessage(),
            );
        }
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($agreementId),
            CommercialCatalogueRecordState::Inactive, $actor, 'deactivate Provider agreement without initial Trial terms');
        $agreement = new CommercialProviderAgreementDefinition(
            $provider->value, CommercialPolicyModel::DirectSales, ['product.initial.customer'],
            ['provider.customer.initial.trial'], 'portal.seller', 'portal.issuer', 'portal.collector',
            'provider.beneficiary', 'INR', new DateTimeImmutable('2000-01-01T00:00:00Z'),
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $agreementVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::ProviderAgreement, 'agreement.provider.initial', 1, $agreement->toArray(),
        ), $actor, 'register Provider initial Trial agreement');
        $catalogue->transitionVersion($agreementVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish Provider initial Trial agreement');
        $agreementId = DB::table('commercial_catalogues')->where('stable_reference', 'agreement.provider.initial')
            ->value('id');
        self::assertIsString($agreementId);
        $catalogue->transitionCatalogue(CanonicalIdentifier::fromString($agreementId),
            CommercialCatalogueRecordState::Active, $actor, 'activate Provider initial Trial agreement');
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Fixture', 'legal_form' => 'Company',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Fixture', 'legal_identity_id' => $legal->value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_entities')->insert([
            'id' => $business->value, 'kind' => 'organization', 'professional_identity_id' => $professional->value,
            'state' => 'Draft', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('service_provider_relationships')->insert([
            'organization_id' => $business->value, 'provider_kind' => 'sub', 'sub_portal_id' => $provider->value,
            'version' => 1, 'effective_at' => DB::raw('clock_timestamp()'),
        ]);
        $attempt = CanonicalIdentifier::generate()->value;
        DB::table('execution_attempts')->insert([
            'id' => $attempt, 'owner' => 'business-identity', 'operation' => $plan->operation(),
            'context_key' => $trusted->context->value, 'request_key' => $attempt, 'status' => 'pending',
            'request_binding' => $plan->binding($trusted), 'fingerprint' => hash('sha256', $attempt), 'created_at' => now(),
        ]);

        $acceptanceVerifier = new AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier;
        $provisioning = new CommercialInitialProvisioning($this, new CapacityReservation, $acceptanceVerifier);
        try {
            DB::transaction(fn () => $provisioning->establishConfiguredTrial(
                $trusted, $plan, $attempt, 'reject indirect Customer Trial without Provider capacity',
            ));
            self::fail('An indirect Customer Trial committed without Provider Customer Capacity.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Capacity unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_subscriptions')->where('subject_reference', $business->value)
            ->where('family', CommercialSubscriptionFamily::Customer->value)->count());
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $attempt)->count());
        DB::table('capacity_pools')->where('pool_key', 'providers.customers.fixture')->update(['limit_value' => 1]);

        DB::transaction(fn () => $provisioning->establishConfiguredTrial(
            $trusted, $plan, $attempt, 'establish indirect Customer Trial with Provider capacity',
        ));

        self::assertSame('trial', DB::table('commercial_subscriptions')->where('subject_reference', $business->value)
            ->where('family', CommercialSubscriptionFamily::Customer->value)->value('state'));
        self::assertSame($business->value, DB::table('capacity_allocations')->where('attempt_id', $attempt)
            ->where('pool_key', 'providers.customers.fixture')->value('subject_key'));
        self::assertSame($plan->accountBinding, DB::table('capacity_allocations')->where('attempt_id', $attempt)
            ->where('pool_key', 'users.fixture')->value('subject_key'));
        self::assertSame(2, DB::table('capacity_allocations')->where('attempt_id', $attempt)->count());
        self::assertSame('agreement.provider.initial', $acceptanceVerifier->bindings[1]['provider_agreement_reference']);
        self::assertSame(1, $acceptanceVerifier->bindings[1]['provider_agreement_version']);
        $capacityBindings = $acceptanceVerifier->bindings[1]['capacity_bindings'];
        self::assertIsArray($capacityBindings);
        self::assertSame(['capacity.initial.users', 'capacity.provider.customers'],
            array_column($capacityBindings, 'capacity_reference'));
        self::assertSame([1, 1], array_column($capacityBindings, 'capacity_version'));
        self::assertNotNull($this->initialActivationEvidence);
        self::assertSame('agreement.provider.initial', $this->initialActivationEvidence['provider_agreement']);
        self::assertSame(1, $this->initialActivationEvidence['provider_agreement_version']);
        self::assertSame($capacityBindings, $this->initialActivationEvidence['capacity_bindings']);
    }

    public function test_zero_initial_user_capacity_rolls_back_the_configured_trial(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $this->activateOffer($catalogue, $actor, 'initial.trial.customer.no-capacity', new DateTimeImmutable('2000-01-01T00:00:00Z'));
        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', CanonicalIdentifier::generate(), 'provisioning');
        $business = CanonicalIdentifier::generate();
        $accountBinding = hash('sha256', 'initial-account-binding-no-capacity');
        $plan = new CreationPlan($business, BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, $accountBinding,
            commercialAcceptance: new CreationOfferAcceptance('acceptance:creation:no-capacity', 'activation:master-14.8'));
        DB::table('capacity_pools')->insert(['pool_key' => 'users.fixture', 'limit_value' => 0, 'version' => 1]);
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Fixture', 'legal_form' => 'Company',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Fixture', 'legal_identity_id' => $legal->value,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_entities')->insert([
            'id' => $business->value, 'kind' => 'organization', 'professional_identity_id' => $professional->value,
            'state' => 'Draft', 'version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('service_provider_relationships')->insert([
            'organization_id' => $business->value, 'provider_kind' => 'main', 'version' => 1,
            'effective_at' => DB::raw('clock_timestamp()'),
        ]);
        $attempt = CanonicalIdentifier::generate()->value;
        DB::table('execution_attempts')->insert([
            'id' => $attempt, 'owner' => 'business-identity', 'operation' => $plan->operation(),
            'context_key' => $trusted->context->value, 'request_key' => $attempt, 'status' => 'pending',
            'request_binding' => $plan->binding($trusted), 'fingerprint' => hash('sha256', $attempt), 'created_at' => now(),
        ]);

        try {
            DB::transaction(fn () => (new CommercialInitialProvisioning(
                $this, new CapacityReservation, new AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier,
            ))
                ->establishConfiguredTrial($trusted, $plan, $attempt,
                    'reject initial Trial without required User capacity'));
            self::fail('Initial Trial provisioning succeeded without a required User capacity slot.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Capacity unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->count());
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $attempt)->count());
        self::assertSame('pending', DB::table('execution_attempts')->where('id', $attempt)->value('status'));
    }

    public function test_failure_after_initial_subscription_and_user_reservation_rolls_back_the_creation_boundary(): void
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = $this->storeWithActiveProduct($actor);
        $this->activateOffer($catalogue, $actor, 'initial.trial.customer.rollback',
            new DateTimeImmutable('2000-01-01T00:00:00Z'));
        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', CanonicalIdentifier::generate(),
            'provisioning');
        $business = CanonicalIdentifier::generate();
        $accountBinding = hash('sha256', 'initial-account-binding-rollback');
        $plan = new CreationPlan($business, BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, $accountBinding,
            commercialAcceptance: new CreationOfferAcceptance('acceptance:creation:rollback', 'activation:master-14.8'));
        DB::table('capacity_pools')->insert(['pool_key' => 'users.fixture', 'limit_value' => 1, 'version' => 1]);
        $attempt = CanonicalIdentifier::generate();
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();

        $rolledBack = false;
        try {
            DB::transaction(function () use ($trusted, $business, $plan, $attempt, $legal, $professional): void {
                DB::table('business_legal_identities')->insert([
                    'id' => $legal->value, 'legal_name' => 'Fixture', 'legal_form' => 'Company',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('business_professional_identities')->insert([
                    'id' => $professional->value, 'trading_name' => 'Fixture', 'legal_identity_id' => $legal->value,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('business_entities')->insert([
                    'id' => $business->value, 'kind' => 'organization',
                    'professional_identity_id' => $professional->value, 'state' => 'Draft', 'version' => 1,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
                DB::table('service_provider_relationships')->insert([
                    'organization_id' => $business->value, 'provider_kind' => 'main', 'version' => 1,
                    'effective_at' => DB::raw('clock_timestamp()'),
                ]);
                DB::table('execution_attempts')->insert([
                    'id' => $attempt->value, 'owner' => 'business-identity', 'operation' => $plan->operation(),
                    'context_key' => $trusted->context->value, 'request_key' => $attempt->value,
                    'status' => 'pending', 'request_binding' => $plan->binding($trusted),
                    'fingerprint' => hash('sha256', $attempt->value), 'created_at' => now(),
                ]);

                (new CommercialInitialProvisioning(
                    $this, new CapacityReservation, new AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier,
                ))->establishConfiguredTrial($trusted, $plan, $attempt->value,
                    'establish initial Trial before simulated account writer failure');

                throw new InvalidArgumentException('Synthetic initial account writer failure.');
            });
        } catch (InvalidArgumentException $exception) {
            $rolledBack = $exception->getMessage() === 'Synthetic initial account writer failure.';
        }
        self::assertTrue($rolledBack);

        self::assertDatabaseMissing('business_entities', ['id' => $business->value]);
        self::assertSame(0, DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->count());
        self::assertSame(0, DB::table('commercial_subscription_history')
            ->whereRaw("snapshot->>'subject_reference' = ?", [$business->value])->count());
        self::assertSame(0, DB::table('capacity_allocations')->where('attempt_id', $attempt->value)->count());
        self::assertDatabaseMissing('execution_attempts', ['id' => $attempt->value]);
    }

    private function storeWithActiveProduct(
        CanonicalIdentifier $actor,
        bool $withModule = false,
        bool $withEntitlement = false,
    ): CommercialCatalogueDefinitionStore {
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $capacityVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity, 'capacity.initial.users', 1,
            ['kind' => 'client', 'measurement_reference' => 'measurement.initial.users',
                'reservation_reference' => 'users.fixture', 'restriction_references' => []],
        ), $actor, 'register initial user capacity');
        $catalogue->transitionVersion($capacityVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish initial user capacity');
        $capacityCatalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'capacity.initial.users')->value('id');
        self::assertIsString($capacityCatalogueId);
        $capacityCatalogue = CanonicalIdentifier::fromString($capacityCatalogueId);
        $catalogue->transitionCatalogue($capacityCatalogue, CommercialCatalogueRecordState::Active,
            $actor, 'activate initial user capacity');
        $moduleReferences = [];
        $entitlementReferences = [];
        if ($withEntitlement) {
            $entitlement = $catalogue->registerDraft(new CommercialCatalogueDefinition(
                CommercialCatalogueRecordType::Entitlement, 'entitlement.initial.trial', 1,
                ['value_type' => 'integer', 'unit' => 'unit.users', 'context' => 'context.customer',
                    'composition' => 'additive', 'configured_value' => ['state' => 'finite', 'value' => 1]],
            ), $actor, 'register initial Trial Entitlement');
            $catalogue->transitionVersion($entitlement, 1, CommercialCatalogueVersionState::Published,
                $actor, 'publish initial Trial Entitlement');
            $entitlementReferences = ['entitlement.initial.trial'];
        }
        if ($withModule) {
            $module = $catalogue->registerDraft(new CommercialCatalogueDefinition(
                CommercialCatalogueRecordType::Module, 'module.initial.customer', 1, [
                    'module_id' => CanonicalIdentifier::generate()->value,
                    'supported_entity_types' => ['organization'], 'resources' => ['module.settings'],
                    'actions' => ['read'], 'bindings' => [['resource' => 'module.settings', 'action' => 'read']],
                ],
            ), $actor, 'register initial Customer module');
            $catalogue->transitionVersion($module, 1, CommercialCatalogueVersionState::Published, $actor,
                'publish initial Customer module');
            $moduleReferences = ['module.initial.customer'];
        }
        $productVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'product.initial.customer', 1,
            ['family' => 'customer', 'module_references' => $moduleReferences,
                'entitlement_references' => $entitlementReferences,
                'capacity_references' => ['capacity.initial.users'], 'compatibility_references' => [],
                'allowed_addon_types' => [], 'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register initial customer product');
        $catalogue->transitionVersion($productVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish initial customer product');
        $productCatalogueId = DB::table('commercial_catalogues')
            ->where('stable_reference', 'product.initial.customer')->value('id');
        self::assertIsString($productCatalogueId);
        $productCatalogue = CanonicalIdentifier::fromString($productCatalogueId);
        $catalogue->transitionCatalogue($productCatalogue, CommercialCatalogueRecordState::Active,
            $actor, 'activate initial customer product');
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:initial-customer', 'main-portal:direct',
        ), $actor, 'register initial Customer commercial account');

        return $catalogue;
    }

    private function activateOffer(
        CommercialCatalogueDefinitionStore $catalogue,
        CanonicalIdentifier $actor,
        string $reference,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until = null,
    ): CanonicalIdentifier {
        $id = $this->registerOffer($catalogue, $actor, $reference, $from, $until);
        $catalogue->transitionCatalogue($id, CommercialCatalogueRecordState::Active, $actor,
            'activate configured initial Trial offer');

        return $id;
    }

    private function registerOffer(
        CommercialCatalogueDefinitionStore $catalogue,
        CanonicalIdentifier $actor,
        string $reference,
        DateTimeImmutable $from,
        ?DateTimeImmutable $until = null,
        array $entitlementReferences = [],
    ): CanonicalIdentifier {
        $acceptedTerms = ['terms_reference' => 'approved.initial.trial.v1', 'trial_entitlement_references' => $entitlementReferences];
        $offer = new CommercialInitialOfferDefinition(
            CommercialSubscriptionFamily::Customer, null, 'commercial-account:initial-customer', 'main-portal:direct',
            'product.initial.customer', 1,
            $acceptedTerms,
            2592000, 'users.fixture', null, 60, $from, $until,
        );
        $version = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::InitialOffer, $reference, 1, $offer->toArray(),
        ), $actor, 'register configured initial Trial offer');
        $catalogue->transitionVersion($version, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish configured initial Trial offer');

        $catalogueId = DB::table('commercial_catalogues')
            ->where('record_type', CommercialCatalogueRecordType::InitialOffer->value)
            ->where('stable_reference', $reference)->value('id');
        self::assertIsString($catalogueId);

        return CanonicalIdentifier::fromString($catalogueId);
    }
}
