<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\TemplateSelection;
use App\Application\Commercial\CommercialAccountDefinition;
use App\Application\Commercial\CommercialAccountStore;
use App\Application\Commercial\CommercialCatalogueDefinition;
use App\Application\Commercial\CommercialCatalogueDefinitionStore;
use App\Application\Commercial\CommercialCatalogueRecordState;
use App\Application\Commercial\CommercialCatalogueRecordType;
use App\Application\Commercial\CommercialCatalogueVersionState;
use App\Application\Commercial\CommercialInitialOffer;
use App\Application\Commercial\CommercialInitialProvisioning;
use App\Application\Commercial\CommercialOfferResolver;
use App\Application\Commercial\CommercialOfferSelection;
use App\Application\Commercial\CommercialPolicyModel;
use App\Application\Commercial\CommercialProviderAgreementDefinition;
use App\Application\Commercial\CommercialSubscriptionActivationBinding;
use App\Application\Commercial\CommercialSubscriptionDefinition;
use App\Application\Commercial\CommercialSubscriptionFamily;
use App\Application\Commercial\CommercialSubscriptionProviderMigrationAcceptanceBinding;
use App\Application\Commercial\CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier;
use App\Application\Commercial\CommercialSubscriptionProviderMigrationCutoverBinding;
use App\Application\Commercial\CommercialSubscriptionProviderMigrationCutoverEvidenceVerifier;
use App\Application\Commercial\CommercialSubscriptionProviderMigrationDefinition;
use App\Application\Commercial\CommercialSubscriptionRenewalDefinition;
use App\Application\Commercial\CommercialSubscriptionRestorationBinding;
use App\Application\Commercial\CommercialSubscriptionState;
use App\Application\Commercial\CommercialSubscriptionStore;
use App\Application\Commercial\CommercialTrialConversionAcceptanceBinding;
use App\Application\Commercial\CommercialTrialConversionAcceptanceEvidenceVerifier;
use App\Application\Commercial\CommercialTrialConversionAcceptanceStore;
use App\Application\Commercial\CommercialTrialConversionDefinition;
use App\Application\Commercial\CommercialTrialRepeatEligibilityBinding;
use App\Application\Commercial\DatabaseCommercialTrialConversionAcceptanceEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialSubscriptionActivationEvidenceVerifier;
use App\Application\Commercial\FailClosedCommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier;
use App\Application\Execution\CapacityReservation;
use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationCapacity;
use App\Application\Provisioning\CreationOfferAcceptance;
use App\Application\Provisioning\CreationPlan;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier;
use Tests\Support\AcceptingCommercialSubscriptionActivationEvidenceVerifier;
use Tests\Support\AcceptingCommercialSubscriptionRestorationEligibilityEvidenceVerifier;
use Tests\Support\AcceptingCommercialTrialConversionCapacityEvidenceVerifier;
use Tests\Support\AcceptingCommercialTrialRepeatEligibilityEvidenceVerifier;
use Tests\Support\CommercialSubscriptionTestSupport;
use Tests\TestCase;

final class CommercialSubscriptionLifecycleTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    /** @var list<string> */
    private array $operations = [];

    private ?string $deniedOperation = null;

    public function test_trial_conversion_acceptance_is_immutable_and_bound_to_exact_trial_and_paid_terms(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $trial = $store->createPending($this->definition(), $actor, 'create accepted conversion Trial');
        $store->transition($trial, 1, CommercialSubscriptionState::Trial, $actor,
            'activate accepted conversion Trial');
        $this->publishPaidOfferDefinitions($actor);
        $selection = $this->paidOfferSelection();
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $selection->snapshot(),
            new DateTimeImmutable('2029-01-01T00:00:00Z'),
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $trialFingerprint = DB::table('commercial_subscriptions')->where('id', $trial->value)
            ->value('accepted_terms_fingerprint');
        self::assertIsString($trialFingerprint);
        $binding = new CommercialTrialConversionAcceptanceBinding(
            $trial, 2, $trialFingerprint, $replacement, $selection, $actor, 'acceptance:trial-paid-v1',
        );
        $acceptances = new CommercialTrialConversionAcceptanceStore($this);

        $offerReadTransactionLevels = [];
        DB::listen(function (QueryExecuted $query) use (&$offerReadTransactionLevels): void {
            if (str_contains($query->sql, 'commercial_catalogues')) {
                $offerReadTransactionLevels[] = DB::transactionLevel();
            }
        });
        $acceptance = $acceptances->record($binding, $actor, 'record accepted paid Trial conversion terms');
        self::assertNotEmpty($offerReadTransactionLevels);
        foreach ($offerReadTransactionLevels as $transactionLevel) {
            self::assertGreaterThan(0, $transactionLevel,
                'The accepted offer must be revalidated inside its transaction before persistence.');
        }
        self::assertSame($acceptance->value,
            $acceptances->record($binding, $actor, 'replay accepted paid Trial conversion terms')->value);
        (new DatabaseCommercialTrialConversionAcceptanceEvidenceVerifier)->verify($binding);
        $converted = CommercialSubscriptionTestSupport::store(
            $this,
            trialConversionVerifier: new DatabaseCommercialTrialConversionAcceptanceEvidenceVerifier,
        )->scheduleTrialConversion(new CommercialTrialConversionDefinition(
            $trial, 2, $replacement, $selection, 'acceptance:trial-paid-v1',
        ), $actor, 'schedule the exactly accepted Trial conversion');
        self::assertSame(CommercialSubscriptionState::PendingActivation->value,
            DB::table('commercial_subscriptions')->where('id', $converted->value)->value('state'));

        $changedReplacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $selection->snapshot(),
            new DateTimeImmutable('2029-01-01T00:00:00Z'),
            new DateTimeImmutable('2031-01-01T00:00:00Z'),
        );
        $changedBinding = new CommercialTrialConversionAcceptanceBinding(
            $trial, 2, $trialFingerprint, $changedReplacement, $selection, $actor, 'acceptance:trial-paid-v1',
        );
        try {
            $acceptances->record($changedBinding, $actor, 'reject changed accepted paid terms');
            self::fail('A prior acceptance reference was rebound to changed paid terms.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial Trial conversion acceptance reference conflicts.', $exception->getMessage());
        }
        try {
            (new DatabaseCommercialTrialConversionAcceptanceEvidenceVerifier)->verify($changedBinding);
            self::fail('Changed paid terms reused the prior Trial conversion acceptance.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial Trial conversion acceptance evidence is unavailable.', $exception->getMessage());
        }
        $this->deniedOperation = 'commercial_subscriptions.convert_trial';
        $deniedBinding = new CommercialTrialConversionAcceptanceBinding(
            $trial, 2, $trialFingerprint, $replacement, $selection, $actor, 'acceptance:trial-paid-denied',
        );
        try {
            $acceptances->record($deniedBinding, $actor, 'deny Trial conversion acceptance evidence');
            self::fail('Unauthorized Trial conversion acceptance was persisted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription renewal denied.', $exception->getMessage());
        }
        self::assertFalse(DB::table('commercial_trial_conversion_acceptances')
            ->where('acceptance_reference', 'acceptance:trial-paid-denied')->exists());
        $this->deniedOperation = null;
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        try {
            $acceptances->record(new CommercialTrialConversionAcceptanceBinding(
                $trial, 2, $trialFingerprint, $replacement, $selection, $actor, 'acceptance:expired-trial',
            ), $actor, 'reject acceptance after Trial cutoff');
            self::fail('A Trial conversion was accepted after the Trial term cutoff.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial Trial conversion acceptance source is unavailable.', $exception->getMessage());
        }
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($this->deniedOperation === $operation) {
            throw new InvalidArgumentException('Commercial subscription renewal denied.');
        }
        $this->operations[] = $operation;
    }

    public function test_initial_trial_selection_reserves_first_user_and_rolls_back_when_capacity_is_missing(): void
    {
        [$actor] = $this->storeWithActiveProduct();
        $this->travelTo(new DateTimeImmutable('2028-05-01T00:00:00Z'));
        $trusted = TrustedContext::fromVerifiedFacts($actor, $actor, 'main', CanonicalIdentifier::generate(), 'provisioning');
        $business = CanonicalIdentifier::generate();
        $binding = hash('sha256', 'test-initial-account');
        $plan = new CreationPlan($business, BusinessKind::Organization, null, null,
            new TemplateSelection(CanonicalIdentifier::generate(), 1), false, $binding,
            commercialAcceptance: new CreationOfferAcceptance('acceptance:fixture', 'approval:fixture'));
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
        $terms = new CommercialSubscriptionDefinition(CommercialSubscriptionFamily::Customer, $business->value,
            'commercial-account:customer-1', 'customer.base', 1,
            ['terms_reference' => 'test.trial', 'trial_entitlement_references' => []],
            new DateTimeImmutable('2028-05-01T00:00:00Z'), new DateTimeImmutable('2028-06-01T00:00:00Z'));
        $offer = new CommercialInitialOffer($terms, CommercialSubscriptionState::Trial, null, 'main-portal:direct',
            new CreationCapacity('users.fixture', null, null), 60, 'acceptance:fixture', 'approval:fixture');
        $acceptanceVerifier = new AcceptingCommercialInitialOfferAcceptanceEvidenceVerifier;
        $commercial = new CommercialInitialProvisioning($this, new CapacityReservation, $acceptanceVerifier);
        $unlistedPool = new CommercialInitialOffer($terms, CommercialSubscriptionState::Trial, null, 'main-portal:direct',
            new CreationCapacity('users.unlisted', null, null), 60, 'acceptance:fixture', 'approval:fixture');
        try {
            $commercial->establish($trusted, $plan, $attempt, null, [$unlistedPool], 'reject unlisted capacity pool');
            self::fail('An initial offer reserved capacity omitted from its published product.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Initial commercial capacity is not uniquely included in the published product.',
                $error->getMessage());
        }
        self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->exists());
        $unlistedEntitlement = new CommercialInitialOffer(
            new CommercialSubscriptionDefinition(CommercialSubscriptionFamily::Customer, $business->value,
                'commercial-account:customer-1', 'customer.base', 1,
                ['terms_reference' => 'test.trial', 'trial_entitlement_references' => ['feature.unlisted']],
                new DateTimeImmutable('2028-05-01T00:00:00Z'), new DateTimeImmutable('2028-06-01T00:00:00Z')),
            CommercialSubscriptionState::Trial, null, 'main-portal:direct',
            new CreationCapacity('users.fixture', null, null), 60, 'acceptance:fixture', 'approval:fixture',
        );
        try {
            $commercial->establish($trusted, $plan, $attempt, null, [$unlistedEntitlement],
                'reject entitlement outside published product');
            self::fail('Initial Trial accepted an entitlement outside its published product.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Commercial Trial entitlement is not included in the published product.', $error->getMessage());
        }
        self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->exists());
        foreach ([[], [$offer, $offer], [$offer]] as $candidates) {
            try {
                $commercial->establish($trusted, $plan, $attempt, null, $candidates, 'deny incomplete activation');
                self::fail('Missing, ambiguous or unfunded trial established.');
            } catch (InvalidArgumentException $error) {
                self::assertSame(count($candidates) === 1 ? 'Unknown capacity pool.' : 'Initial Trial selection is missing or ambiguous.',
                    $error->getMessage());
            }
            self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->exists());
        }
        try {
            (new CommercialInitialProvisioning($this, new CapacityReservation))->establish(
                $trusted, $plan, $attempt, null, [$offer], 'reject unverified acceptance evidence',
            );
            self::fail('Initial commercial provisioning accepted unverified evidence references.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Initial commercial acceptance evidence verification is unavailable.', $error->getMessage());
        }
        self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->exists());
        $mismatchedAcceptance = new CommercialInitialOffer($terms, CommercialSubscriptionState::Trial, null,
            'main-portal:direct', new CreationCapacity('users.fixture', null, null), 60,
            'acceptance:other', 'approval:fixture');
        try {
            $commercial->establish($trusted, $plan, $attempt, null, [$mismatchedAcceptance],
                'reject acceptance for different terms');
            self::fail('Evidence for another accepted offer authorized this creation.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Initial commercial acceptance evidence is unavailable.', $error->getMessage());
        }
        self::assertFalse(DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->exists());
        DB::table('capacity_pools')->insert(['pool_key' => 'users.fixture', 'limit_value' => 1, 'version' => 1]);
        $commercial->establish($trusted, $plan, $attempt, null, [$offer], 'establish accepted trial');
        self::assertSame('trial', DB::table('commercial_subscriptions')->where('subject_reference', $business->value)->value('state'));
        self::assertSame($binding, DB::table('capacity_allocations')->where('attempt_id', $attempt)
            ->where('state', 'reserved')->value('subject_key'));
        self::assertSame($attempt, $acceptanceVerifier->bindings[0]['attempt_reference']);
        self::assertSame($actor->value, $acceptanceVerifier->bindings[0]['account_reference']);
        self::assertSame($trusted->context->value, $acceptanceVerifier->bindings[0]['actor_context_reference']);
        self::assertSame($business->value, $acceptanceVerifier->bindings[0]['business_reference']);
        self::assertSame('customer', $acceptanceVerifier->bindings[0]['family']);
        self::assertSame('customer.base', $acceptanceVerifier->bindings[0]['product_reference']);
        self::assertSame($terms->termsFingerprint(), $acceptanceVerifier->bindings[0]['terms_fingerprint']);
        self::assertSame('trial', $acceptanceVerifier->bindings[0]['activation_state']);
        self::assertSame('acceptance:fixture', $acceptanceVerifier->bindings[0]['acceptance_reference']);
        self::assertSame('approval:fixture', $acceptanceVerifier->bindings[0]['activation_evidence']);
        self::assertSame('users.fixture', $acceptanceVerifier->bindings[0]['user_capacity_reference']);
        self::assertSame(60, $acceptanceVerifier->bindings[0]['reservation_seconds']);
    }

    public function test_subscription_creation_rejects_malformed_utf8_and_control_bytes_in_audit_reasons(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $before = DB::table('commercial_subscriptions')->count();

        foreach (["malformed\xC3\x28", "control\x1Fbyte", "delete\x7Fbyte"] as $reason) {
            try {
                $store->createPending($this->definition(), $actor, $reason);
                self::fail('A malformed audit reason was accepted for subscription creation.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Commercial subscription reason is unavailable.', $exception->getMessage());
            }
        }

        self::assertSame($before, DB::table('commercial_subscriptions')->count());
    }

    public function test_creates_pending_subscription_with_immutable_terms_and_history(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending($this->definition(), $actor, 'create reviewed subscription terms');

        $row = DB::table('commercial_subscriptions')->where('id', $subscription->value)->first();
        self::assertNotNull($row);
        self::assertSame('pending_activation', $row->state);
        self::assertEquals(1, $row->revision);
        self::assertIsString($row->accepted_terms_fingerprint);
        self::assertSame(64, strlen($row->accepted_terms_fingerprint));
        self::assertSame(1, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)->count());
        self::assertSame('commercial_subscriptions.create', $this->operations[count($this->operations) - 1]);
    }

    public function test_pending_regular_activation_requires_exact_verified_activation_evidence(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor] = $this->storeWithActiveProduct();
        $store = new CommercialSubscriptionStore($this);
        $subscription = $store->createPending($this->definition(), $actor, 'create regular subscription');

        try {
            $store->transition($subscription, 1, CommercialSubscriptionState::Active, $actor,
                'reject regular activation without evidence');
            self::fail('Pending regular subscription activated without verified conditions.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription activation evidence is required.', $exception->getMessage());
        }
        $binding = CommercialSubscriptionTestSupport::activationBinding($subscription, 1, $actor);
        try {
            $store->transition($subscription, 1, CommercialSubscriptionState::Active, $actor,
                'reject regular activation without authoritative verifier', $binding);
            self::fail('Pending regular subscription activated without an authoritative evidence verifier.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription activation evidence verification is unavailable.',
                $exception->getMessage());
        }

        self::assertSame(CommercialSubscriptionState::PendingActivation->value,
            $store->snapshot($subscription)['state']);
        self::assertSame(1, $store->snapshot($subscription)['revision']);
        self::assertSame(1, DB::table('commercial_subscription_history')
            ->where('subscription_id', $subscription->value)->count());

        $activationVerifier = new AcceptingCommercialSubscriptionActivationEvidenceVerifier;
        $verifiedStore = CommercialSubscriptionTestSupport::store($this, activationVerifier: $activationVerifier);
        $verifiedSubscription = $verifiedStore->createPending($this->definition(), $actor,
            'create exact evidence activation fixture');
        $accepted = CommercialSubscriptionTestSupport::activationBinding($verifiedSubscription, 1, $actor);
        $wrongActor = CanonicalIdentifier::generate();
        $mismatched = new CommercialSubscriptionActivationBinding(
            $accepted->subscription,
            $accepted->expectedRevision,
            $accepted->acceptedSubscription,
            $wrongActor,
            $accepted->activationConditionReference,
            $accepted->evidenceReference,
        );
        try {
            $verifiedStore->transition($verifiedSubscription, 1, CommercialSubscriptionState::Active, $actor,
                'reject mismatched activation actor', $mismatched);
            self::fail('A mismatched actor activation binding reached the evidence verifier.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription activation binding is unavailable.', $exception->getMessage());
        }
        self::assertCount(0, $activationVerifier->bindings);

        $changedTerms = new CommercialSubscriptionDefinition(
            $accepted->acceptedSubscription->family,
            $accepted->acceptedSubscription->subjectReference,
            $accepted->acceptedSubscription->commercialAccountReference,
            $accepted->acceptedSubscription->productReference,
            $accepted->acceptedSubscription->productVersion,
            ['terms_reference' => 'terms.changed-after-acceptance'],
            $accepted->acceptedSubscription->effectiveFrom,
            $accepted->acceptedSubscription->effectiveUntil,
        );
        $mismatchedTerms = new CommercialSubscriptionActivationBinding(
            $accepted->subscription,
            $accepted->expectedRevision,
            $changedTerms,
            $accepted->actor,
            $accepted->activationConditionReference,
            $accepted->evidenceReference,
        );
        try {
            $verifiedStore->transition($verifiedSubscription, 1, CommercialSubscriptionState::Active, $actor,
                'reject changed accepted terms', $mismatchedTerms);
            self::fail('Changed accepted terms reached the activation evidence verifier.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription activation binding is unavailable.', $exception->getMessage());
        }
        self::assertCount(0, $activationVerifier->bindings);

        self::assertSame(2, $verifiedStore->transition($verifiedSubscription, 1,
            CommercialSubscriptionState::Active, $actor, 'activate exact verified subscription', $accepted));
        self::assertCount(1, $activationVerifier->bindings);
        self::assertSame($verifiedSubscription->value,
            $activationVerifier->bindings[0]->subscription->value);
        $historySnapshot = DB::table('commercial_subscription_history')
            ->where('subscription_id', $verifiedSubscription->value)->where('revision', 2)
            ->value('snapshot');
        self::assertIsString($historySnapshot);
        $history = json_decode($historySnapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($history);
        self::assertSame($accepted->toArray(), $history['activation_evidence'] ?? null);
    }

    public function test_trial_activation_rejects_entitlements_absent_from_the_published_product(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $this->travelTo(new DateTimeImmutable('2028-05-01T00:00:00Z'));
        $subscription = $store->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:customer-1', 'commercial-account:customer-1',
            'customer.base', 1,
            ['terms_reference' => 'test.trial', 'trial_entitlement_references' => ['feature.unlisted']],
            new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2028-06-01T00:00:00Z'),
        ), $actor, 'create Trial terms with an unsupported entitlement');

        try {
            $store->transition($subscription, 1, CommercialSubscriptionState::Trial, $actor,
                'reject unsupported Trial entitlement');
            self::fail('A Trial activated an entitlement absent from its published product.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Commercial Trial entitlement is not included in the published product.', $error->getMessage());
        }
        self::assertSame('pending_activation', DB::table('commercial_subscriptions')->where('id', $subscription->value)
            ->value('state'));
        self::assertSame(1, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->count());
    }

    public function test_trial_activation_rejects_duplicate_accepted_entitlement_references(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $base = $this->definition();
        $subscription = $store->createPending(new CommercialSubscriptionDefinition(
            $base->family,
            $base->subjectReference,
            $base->commercialAccountReference,
            $base->productReference,
            $base->productVersion,
            array_replace($base->acceptedTerms,
                ['trial_entitlement_references' => ['feature.portal', 'feature.portal']]),
            $base->effectiveFrom,
            $base->effectiveUntil,
        ), $actor, 'reject duplicate accepted Trial entitlements');

        try {
            $store->transition($subscription, 1, CommercialSubscriptionState::Trial, $actor,
                'reject duplicate Trial entitlement references');
            self::fail('Trial activation accepted duplicate entitlement references.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Accepted subscription entitlement policy is unavailable.', $exception->getMessage());
        }
        self::assertSame('pending_activation', DB::table('commercial_subscriptions')->where('id', $subscription->value)
            ->value('state'));
        self::assertSame(1, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->count());
    }

    public function test_trial_cannot_become_active_without_a_separate_conversion_evidence_path(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending($this->definition(), $actor, 'create convertible Trial');
        $store->transition($subscription, 1, CommercialSubscriptionState::Trial, $actor, 'activate Trial');

        try {
            $store->transition($subscription, 2, CommercialSubscriptionState::Active, $actor,
                'reject conversion without separately accepted terms');
            self::fail('A Trial became Active without a conversion evidence path.');
        } catch (InvalidArgumentException $error) {
            self::assertSame(
                'Trial conversion requires separately accepted terms and verified activation conditions.',
                $error->getMessage(),
            );
        }
        self::assertSame('trial', DB::table('commercial_subscriptions')->where('id', $subscription->value)
            ->value('state'));
        self::assertSame(2, DB::table('commercial_subscriptions')->where('id', $subscription->value)
            ->value('revision'));
        self::assertSame(2, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->count());
    }

    public function test_transition_rejects_accepted_terms_changed_without_matching_fingerprint(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending($this->definition(), $actor, 'create integrity fixture');
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'accepted_terms' => json_encode(['price_reference' => 'changed.price'], JSON_THROW_ON_ERROR),
        ]);

        try {
            $store->transition($subscription, 1, CommercialSubscriptionState::Active, $actor,
                'reject altered accepted terms');
            self::fail('Subscription with altered accepted terms was activated.');
        } catch (InvalidArgumentException $error) {
            self::assertSame('Subscription accepted terms integrity check failed.', $error->getMessage());
        }
        self::assertSame('pending_activation', DB::table('commercial_subscriptions')->where('id', $subscription->value)
            ->value('state'));
    }

    public function test_snapshot_rejects_subscription_terms_without_a_matching_fingerprint(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending($this->definition(), $actor, 'create subscription snapshot fixture');
        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'accepted_terms' => json_encode(['terms_reference' => 'changed.snapshot.terms'], JSON_THROW_ON_ERROR),
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Subscription accepted terms integrity check failed.');
        $store->snapshot($subscription);
    }

    public function test_enforces_the_authoritative_subscription_state_graph_and_revision(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending($this->definition(), $actor, 'create subscription lifecycle fixture');

        self::assertSame(2, $store->transition($subscription, 1, CommercialSubscriptionState::Trial, $actor, 'activate eligible trial'));
        $this->travelTo(new DateTimeImmutable('2029-01-02T00:00:00Z'));
        self::assertSame(3, $store->transition($subscription, 2, CommercialSubscriptionState::GracePeriod, $actor, 'enter approved grace period'));
        self::assertSame(4, $store->transition($subscription, 3, CommercialSubscriptionState::Suspended, $actor, 'suspend subscription'));
        self::assertSame(5, CommercialSubscriptionTestSupport::cancelAtTermEnd($this, $subscription, 4, $actor,
            'cancel subscription at governed boundary'));

        try {
            $store->transition($subscription, 5, CommercialSubscriptionState::Active, $actor, 'reject terminal revival');
            self::fail('A cancelled subscription was revived.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('transition', strtolower($exception->getMessage()));
        }
        self::assertSame(5, DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('revision'));
        self::assertSame(5, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)->count());
    }

    public function test_subscription_cannot_be_cancelled_without_a_scheduled_end_of_term_order(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending($this->definition(), $actor, 'create cancellation guard fixture');
        CommercialSubscriptionTestSupport::activate($store, $subscription, 1, $actor,
            'activate cancellation guard fixture');

        try {
            $store->transition($subscription, 2, CommercialSubscriptionState::Cancelled, $actor,
                'reject immediate cancellation without accepted order');
            self::fail('A subscription was cancelled without its accepted end-of-term Order.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription cancellation evidence is required.', $exception->getMessage());
        }

        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('state'));
        self::assertSame(2, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)->count());
    }

    public function test_grace_transition_requires_an_accepted_effective_window(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending($this->definition(), $actor, 'create grace policy fixture');
        CommercialSubscriptionTestSupport::activate($store, $subscription, 1, $actor, 'activate subscription');

        $this->expectExceptionMessage('Commercial Grace terms are unavailable or outside their effective window.');
        $store->transition($subscription, 2, CommercialSubscriptionState::GracePeriod, $actor,
            'reject grace without accepted window');
    }

    public function test_trial_extension_uses_accepted_count_and_duration_limits(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $base = $this->definition();
        $definition = new CommercialSubscriptionDefinition(
            $base->family,
            $base->subjectReference,
            $base->commercialAccountReference,
            $base->productReference,
            $base->productVersion,
            $base->acceptedTerms + ['trial_extension_policy' => [
                'maximum_count' => 1,
                'maximum_seconds_per_extension' => 3600,
            ]],
            $base->effectiveFrom,
            $base->effectiveUntil,
        );
        $subscription = $store->createPending($definition, $actor, 'create extendable Trial');
        $store->transition($subscription, 1, CommercialSubscriptionState::Trial, $actor, 'activate extendable Trial');
        $originalUntil = DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('effective_until');

        try {
            $store->extendTrial($subscription, 2, 3601, $actor, 'reject extension over accepted duration');
            self::fail('A Trial extension exceeded its accepted per-extension duration.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Accepted Trial extension policy is unavailable.', $exception->getMessage());
        }
        self::assertSame($originalUntil,
            DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('effective_until'));
        self::assertSame(2, (int) DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('revision'));

        self::assertSame(3, $store->extendTrial($subscription, 2, 3600, $actor, 'extend within accepted limits'));
        self::assertGreaterThan($originalUntil,
            DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('effective_until'));
        self::assertSame(1, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->whereRaw("snapshot->>'event' = ?", ['trial_extension'])->count());

        $this->expectExceptionMessage('Accepted Trial extension count is exhausted.');
        $store->extendTrial($subscription, 3, 3600, $actor, 'reject extension beyond accepted count');
    }

    public function test_trial_without_accepted_extension_policy_cannot_be_extended(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending($this->definition(), $actor, 'create non-extendable Trial');
        $store->transition($subscription, 1, CommercialSubscriptionState::Trial, $actor, 'activate non-extendable Trial');

        $this->expectExceptionMessage('Accepted Trial extension policy is unavailable.');
        $store->extendTrial($subscription, 2, 60, $actor, 'reject Trial extension without accepted policy');
    }

    public function test_trial_extension_cannot_cross_its_accepted_grace_window(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $base = $this->definition();
        $definition = new CommercialSubscriptionDefinition(
            $base->family,
            $base->subjectReference,
            $base->commercialAccountReference,
            $base->productReference,
            $base->productVersion,
            $base->acceptedTerms + ['trial_extension_policy' => [
                'maximum_count' => 1,
                'maximum_seconds_per_extension' => 172800,
            ]],
            $base->effectiveFrom,
            $base->effectiveUntil,
        );
        $subscription = $store->createPending($definition, $actor, 'create Trial with accepted Grace boundary');
        $store->transition($subscription, 1, CommercialSubscriptionState::Trial, $actor,
            'activate Trial with accepted Grace boundary');
        $before = DB::table('commercial_subscriptions')->where('id', $subscription->value)->first();

        try {
            $store->extendTrial($subscription, 2, 86401, $actor,
                'reject Trial extension crossing accepted Grace boundary');
            self::fail('A Trial extension crossed the accepted Grace start.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Trial extension conflicts with the accepted Grace window.', $exception->getMessage());
        }

        $after = DB::table('commercial_subscriptions')->where('id', $subscription->value)->first();
        self::assertSame($before->effective_until, $after->effective_until);
        self::assertSame(2, (int) $after->revision);
        self::assertSame(2, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->count());
        self::assertSame(0, DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->whereRaw("snapshot->>'event' = ?", ['trial_extension'])->count());
    }

    public function test_rejects_stale_revision_duplicate_open_base_and_ineligible_product(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $definition = $this->definition();
        $first = $store->createPending($definition, $actor, 'create first subscription');

        try {
            $store->transition($first, 99, CommercialSubscriptionState::Active, $actor, 'reject stale revision');
            self::fail('A stale subscription revision was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('unavailable', strtolower($exception->getMessage()));
        }

        try {
            $store->createPending($definition, $actor, 'reject duplicate open subscription');
            self::fail('A duplicate open base subscription was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('open commercial subscription', strtolower($exception->getMessage()));
        }

        try {
            $store->createPending(new CommercialSubscriptionDefinition(
                $definition->family, 'subject.other', $definition->commercialAccountReference,
                'missing.product', 1, $definition->acceptedTerms, $definition->effectiveFrom,
            ), $actor, 'reject unavailable product');
            self::fail('A subscription for an ineligible product was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('product', strtolower($exception->getMessage()));
        }
    }

    public function test_rejects_a_product_from_the_other_subscription_family(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:provider-1', 'sub-portal:provider-1',
        ), $actor, 'register provider subscription account');

        try {
            $store->createPending(new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::ServiceProvider,
                'sub-portal:provider-1',
                'commercial-account:provider-1',
                'customer.base',
                1,
                ['price_reference' => 'approved.price.v1', 'policy_reference' => 'approved.policy.v1',
                    'terms_reference' => 'approved.terms.v1'],
                new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
            ), $actor, 'reject product from another subscription family');
            self::fail('A subscription used a product from another subscription family.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription product is not eligible.', $exception->getMessage());
        }
    }

    public function test_expiration_transition_requires_the_effective_term_to_end(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $subscription = $store->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            ['price_reference' => 'approved.price.v1', 'policy_reference' => 'approved.policy.v1',
                'terms_reference' => 'approved.terms.v1'],
            now()->subYear()->toDateTimeImmutable(),
            now()->addYear()->toDateTimeImmutable(),
        ), $actor, 'create non-expired subscription');

        try {
            $store->transition($subscription, 1, CommercialSubscriptionState::Expired,
                $actor, 'reject early subscription expiration');
            self::fail('A non-expired subscription was marked expired.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription validity has not expired.', $exception->getMessage());
        }

        DB::table('commercial_subscriptions')->where('id', $subscription->value)->update([
            'effective_until' => now()->subMinute(),
        ]);
        self::assertSame(2, $store->transition($subscription, 1, CommercialSubscriptionState::Expired,
            $actor, 'expire ended subscription term'));
    }

    public function test_trial_restores_only_inside_its_original_term_without_reissuing(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $id = $store->createPending($this->definition(), $actor, 'review trial');
        $this->travelTo(new DateTimeImmutable('2028-01-01T00:00:00Z'));
        $store->transition($id, 1, CommercialSubscriptionState::Trial, $actor, 'start trial');
        $store->transition($id, 2, CommercialSubscriptionState::Suspended, $actor, 'suspend trial');
        self::assertSame(4, $store->transition($id, 3, CommercialSubscriptionState::Trial, $actor, 'restore trial'));
        $store->transition($id, 4, CommercialSubscriptionState::Suspended, $actor, 'suspend again');
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        try {
            $store->transition($id, 5, CommercialSubscriptionState::Trial, $actor, 'expired restoration');
            self::fail('Expired trial restored.');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('trial term', $error->getMessage());
        }
        self::assertSame(5, DB::table('commercial_subscription_history')->where('subscription_id', $id->value)->count());
    }

    public function test_suspended_trial_cannot_restore_as_active(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $id = $store->createPending($this->definition(), $actor, 'create suspended Trial');
        $store->transition($id, 1, CommercialSubscriptionState::Trial, $actor, 'start Trial');
        $store->transition($id, 2, CommercialSubscriptionState::Suspended, $actor, 'suspend Trial');

        $this->expectExceptionMessage('restoration must retain its prior state');
        $store->transition($id, 3, CommercialSubscriptionState::Active, $actor,
            'reject Trial restoration as Active');
    }

    public function test_suspended_active_subscription_restores_in_its_original_valid_term(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $id = $store->createPending($this->definition(), $actor, 'create restorable subscription');
        CommercialSubscriptionTestSupport::activate($store, $id, 1, $actor, 'activate subscription');
        $store->transition($id, 2, CommercialSubscriptionState::Suspended, $actor, 'suspend subscription');

        self::assertSame(4, $store->transition($id, 3, CommercialSubscriptionState::Active, $actor,
            'restore Active before its term ends'));
    }

    public function test_suspended_subscription_restoration_fails_closed_without_current_restriction_verification(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor] = $this->storeWithActiveProduct();
        $restorationVerifier = new AcceptingCommercialSubscriptionRestorationEligibilityEvidenceVerifier;
        $store = CommercialSubscriptionTestSupport::store($this, restorationVerifier: $restorationVerifier);
        $subscription = $store->createPending($this->definition(), $actor, 'create restoration verification fixture');
        CommercialSubscriptionTestSupport::activate($store, $subscription, 1, $actor,
            'activate restoration verification fixture');
        $store->transition($subscription, 2, CommercialSubscriptionState::Suspended, $actor,
            'suspend restoration verification fixture');

        try {
            (new CommercialSubscriptionStore($this))->transition($subscription, 3,
                CommercialSubscriptionState::Active, $actor, 'reject restoration without current checks');
            self::fail('A suspended subscription restored without current restriction verification.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription restoration eligibility verification is unavailable.',
                $exception->getMessage());
        }
        self::assertSame('suspended', DB::table('commercial_subscriptions')->where('id', $subscription->value)
            ->value('state'));
        self::assertSame(3, DB::table('commercial_subscriptions')->where('id', $subscription->value)->value('revision'));
        self::assertCount(0, $restorationVerifier->bindings);

        self::assertSame(4, $store->transition($subscription, 3, CommercialSubscriptionState::Active, $actor,
            'restore after current checks accept the exact term'));
        self::assertCount(1, $restorationVerifier->bindings);
        self::assertInstanceOf(CommercialSubscriptionRestorationBinding::class, $restorationVerifier->bindings[0]);
        self::assertSame($subscription->value, $restorationVerifier->bindings[0]->subscription->value);
        self::assertSame('suspended', $restorationVerifier->bindings[0]->currentState->value);
        self::assertSame('suspended', $restorationVerifier->bindings[0]->priorState->value);
        self::assertSame('active', $restorationVerifier->bindings[0]->targetState->value);
        self::assertSame('suspend restoration verification fixture', $restorationVerifier->bindings[0]->suspensionReason);
        self::assertSame($this->definition()->termsFingerprint(),
            $restorationVerifier->bindings[0]->acceptedTermsFingerprint);
        $restoredHistory = DB::table('commercial_subscription_history')->where('subscription_id', $subscription->value)
            ->where('revision', 4)->value('snapshot');
        self::assertIsString($restoredHistory);
        $restoredSnapshot = json_decode($restoredHistory, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($restoredSnapshot);
        self::assertSame($restorationVerifier->bindings[0]->toArray(), $restoredSnapshot['restoration_evidence'] ?? null);
    }

    public function test_suspended_active_subscription_cannot_restore_after_its_term(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $id = $store->createPending($this->definition(), $actor, 'create suspended subscription');
        CommercialSubscriptionTestSupport::activate($store, $id, 1, $actor, 'activate subscription');
        $store->transition($id, 2, CommercialSubscriptionState::Suspended, $actor, 'suspend subscription');
        DB::table('commercial_subscriptions')->where('id', $id->value)->update([
            'effective_until' => '2028-05-01T00:00:00Z',
        ]);

        $this->expectExceptionMessage('term is unavailable for restoration');
        $store->transition($id, 3, CommercialSubscriptionState::Active, $actor,
            'reject expired Active restoration');
    }

    public function test_open_ended_term_cannot_become_a_trial(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $term = $this->definition();
        $id = $store->createPending(new CommercialSubscriptionDefinition(
            $term->family, $term->subjectReference, $term->commercialAccountReference,
            $term->productReference, $term->productVersion, $term->acceptedTerms, $term->effectiveFrom,
        ), $actor, 'review open term');
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        $this->expectExceptionMessage('trial term is unavailable');
        $store->transition($id, 1, CommercialSubscriptionState::Trial, $actor, 'deny unlimited trial');
    }

    public function test_trial_activation_requires_explicit_accepted_entitlement_policy(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $id = $store->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            ['terms_reference' => 'approved.terms.v1'],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        ), $actor, 'create trial candidate without entitlement policy');

        $this->expectExceptionMessage('Accepted subscription entitlement policy is unavailable.');
        $store->transition($id, 1, CommercialSubscriptionState::Trial, $actor,
            'reject trial without accepted entitlement policy');
    }

    public function test_initial_trial_offer_requires_explicit_accepted_entitlement_policy(): void
    {
        $definition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            ['terms_reference' => 'approved.terms.v1'],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );

        $this->expectExceptionMessage('Accepted subscription entitlement policy is unavailable.');
        new CommercialInitialOffer($definition, CommercialSubscriptionState::Trial, null, 'main-portal:direct',
            new CreationCapacity('users.fixture', null, null), 60, 'acceptance:fixture', 'approval:fixture');
    }

    public function test_trial_cannot_be_reactivated_after_a_previous_trial_for_the_same_subject_and_family(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $first = $store->createPending($this->definition(), $actor, 'create first trial candidate');
        self::assertSame(2, $store->transition($first, 1, CommercialSubscriptionState::Trial,
            $actor, 'activate first trial'));
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        self::assertSame(3, CommercialSubscriptionTestSupport::cancelAtTermEnd($this, $first, 2, $actor,
            'end first trial arrangement'));

        $second = $store->createPending(new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $this->definition()->acceptedTerms,
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2031-01-01T00:00:00+00:00'),
        ), $actor, 'create second commercial arrangement');

        $this->expectExceptionMessage('trial eligibility is unavailable');
        $store->transition($second, 1, CommercialSubscriptionState::Trial, $actor,
            'reject repeated trial activation');
    }

    public function test_authorized_repeat_trial_requires_exact_prior_history_and_current_terms_evidence(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor] = $this->storeWithActiveProduct();
        $verifier = new AcceptingCommercialTrialRepeatEligibilityEvidenceVerifier;
        $store = CommercialSubscriptionTestSupport::store($this, $verifier);
        $first = $store->createPending($this->definition(), $actor, 'create original Trial');
        $store->transition($first, 1, CommercialSubscriptionState::Trial, $actor, 'activate original Trial');
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        CommercialSubscriptionTestSupport::cancelAtTermEnd($this, $first, 2, $actor, 'end original Trial');

        $this->travelTo(new DateTimeImmutable('2030-01-02T00:00:00Z'));
        $terms = $this->definition()->acceptedTerms + [
            'trial_repeat_eligibility_reference' => 'trial-repeat:approved-1',
            'trial_repeat_activation_evidence' => 'trial-repeat-evidence:approved-1',
        ];
        $secondDefinition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $terms,
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2031-01-01T00:00:00+00:00'),
        );
        $second = $store->createPending($secondDefinition, $actor, 'create explicitly eligible repeat Trial');
        $store->transition($second, 1, CommercialSubscriptionState::Trial, $actor,
            'activate explicitly eligible repeat Trial');

        self::assertCount(1, $verifier->bindings);
        self::assertInstanceOf(CommercialTrialRepeatEligibilityBinding::class, $verifier->bindings[0]);
        self::assertSame(CommercialSubscriptionFamily::Customer, $verifier->bindings[0]->family);
        self::assertSame('organization:customer-1', $verifier->bindings[0]->subjectReference);
        self::assertSame($second->value, $verifier->bindings[0]->currentSubscription->value);
        self::assertSame([$first->value], $verifier->bindings[0]->priorTrialSubscriptionIds);
        self::assertSame($secondDefinition->termsFingerprint(), $verifier->bindings[0]->acceptedTermsFingerprint);
    }

    public function test_repeat_trial_evidence_fails_closed_without_a_configured_verifier(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $first = $store->createPending($this->definition(), $actor, 'create original Trial');
        $store->transition($first, 1, CommercialSubscriptionState::Trial, $actor, 'activate original Trial');
        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        CommercialSubscriptionTestSupport::cancelAtTermEnd($this, $first, 2, $actor, 'end original Trial');

        $this->travelTo(new DateTimeImmutable('2030-01-02T00:00:00Z'));
        $definition = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $this->definition()->acceptedTerms + [
                'trial_repeat_eligibility_reference' => 'trial-repeat:approved-1',
                'trial_repeat_activation_evidence' => 'trial-repeat-evidence:approved-1',
            ],
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2031-01-01T00:00:00+00:00'),
        );
        $second = $store->createPending($definition, $actor, 'create repeat Trial with evidence references');

        $this->expectExceptionMessage('repeat eligibility evidence verification is unavailable');
        $store->transition($second, 1, CommercialSubscriptionState::Trial, $actor,
            'reject repeat Trial without production verifier');
    }

    public function test_schedules_a_non_overlapping_renewal_as_a_new_logical_subscription(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $current = $store->createPending($this->definition(), $actor, 'create current subscription');
        CommercialSubscriptionTestSupport::activate($store, $current, 1, $actor, 'activate current subscription');

        $renewal = $store->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
            $current,
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer,
                'organization:customer-1',
                'commercial-account:customer-1',
                'customer.base',
                1,
                ['price_reference' => 'approved.price.v2', 'policy_reference' => 'approved.policy.v2'],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ),
        ), $actor, 'schedule accepted renewal');

        self::assertSame('pending_activation', DB::table('commercial_subscriptions')
            ->where('id', $renewal->value)->value('state'));
        self::assertSame($current->value, DB::table('commercial_subscriptions')
            ->where('id', $renewal->value)->value('replaces_subscription_id'));

        $this->travelTo(new DateTimeImmutable('2028-12-31T23:59:59Z'));
        $activation = CommercialSubscriptionTestSupport::activationBinding($renewal, 1, $actor);
        try {
            $store->transition($renewal, 1, CommercialSubscriptionState::Active, $actor,
                'reject renewal before its accepted cutover', $activation);
            self::fail('A scheduled renewal activated before its accepted effective time.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription term is not currently valid.', $exception->getMessage());
        }
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $current->value)->value('state'));
        self::assertSame('pending_activation', DB::table('commercial_subscriptions')->where('id', $renewal->value)->value('state'));

        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        self::assertSame(2, $store->transition($renewal, 1, CommercialSubscriptionState::Active, $actor,
            'activate renewal at its accepted cutover', $activation));
        self::assertSame('expired', DB::table('commercial_subscriptions')->where('id', $current->value)->value('state'));
        self::assertSame('active', DB::table('commercial_subscriptions')->where('id', $renewal->value)->value('state'));
        self::assertSame('expired', DB::table('commercial_subscription_history')
            ->where('subscription_id', $current->value)->where('revision', 3)->value('to_state'));
    }

    public function test_database_rejects_overlapping_scheduled_subscription_terms(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $current = $store->createPending($this->definition(), $actor, 'create current subscription for overlap guard');
        CommercialSubscriptionTestSupport::activate($store, $current, 1, $actor,
            'activate current subscription for overlap guard');

        $overlap = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            ['terms_reference' => 'approved.overlapping.terms'],
            new DateTimeImmutable('2028-06-01T00:00:00Z'),
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $id = CanonicalIdentifier::generate();
        try {
            DB::transaction(function () use ($id, $overlap, $actor): void {
                DB::table('commercial_subscriptions')->insert([
                    'id' => $id->value,
                    'family' => $overlap->family->value,
                    'subject_reference' => $overlap->subjectReference,
                    'commercial_account_reference' => $overlap->commercialAccountReference,
                    'product_reference' => $overlap->productReference,
                    'product_version' => $overlap->productVersion,
                    'accepted_terms' => $overlap->canonicalTerms(),
                    'accepted_terms_fingerprint' => $overlap->termsFingerprint(),
                    'effective_from' => $overlap->effectiveFrom,
                    'effective_until' => $overlap->effectiveUntil,
                    'state' => CommercialSubscriptionState::PendingActivation->value,
                    'revision' => 1,
                    'actor_reference' => $actor->value,
                    'reason' => 'test overlapping subscription terms',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::statement('SET CONSTRAINTS commercial_subscription_term_overlap_guard IMMEDIATE');
            });
            self::fail('The database accepted overlapping subscription terms.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('Commercial subscription terms overlap', $exception->getMessage());
        }
        self::assertFalse(DB::table('commercial_subscriptions')->where('id', $id->value)->exists());
    }

    public function test_trial_conversion_requires_exact_acceptance_and_schedules_a_new_paid_term_after_trial(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $trial = $store->createPending($this->definition(), $actor, 'create Trial for accepted conversion');
        $store->transition($trial, 1, CommercialSubscriptionState::Trial, $actor, 'activate Trial for conversion');
        $this->publishPaidOfferDefinitions($actor);
        $selection = $this->paidOfferSelection();
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $selection->snapshot(),
            new DateTimeImmutable('2029-01-01T00:00:00Z'),
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $verifier = new class implements CommercialTrialConversionAcceptanceEvidenceVerifier
        {
            /** @var list<CommercialTrialConversionAcceptanceBinding> */
            public array $bindings = [];

            public function verify(CommercialTrialConversionAcceptanceBinding $binding): void
            {
                $this->bindings[] = $binding;
            }
        };
        $conversionStore = CommercialSubscriptionTestSupport::store($this, trialConversionVerifier: $verifier);
        $conversion = new CommercialTrialConversionDefinition($trial, 2, $replacement, $selection, 'acceptance:paid-v2');

        $paid = $conversionStore->scheduleTrialConversion($conversion, $actor, 'schedule accepted Trial conversion');

        self::assertSame(1, count($verifier->bindings));
        self::assertSame('acceptance:paid-v2', $verifier->bindings[0]->toArray()['acceptance_reference']);
        self::assertSame($trial->value, DB::table('commercial_subscriptions')->where('id', $paid->value)
            ->value('replaces_subscription_id'));
        self::assertSame(CommercialSubscriptionState::Trial->value,
            DB::table('commercial_subscriptions')->where('id', $trial->value)->value('state'));
        self::assertSame(CommercialSubscriptionState::PendingActivation->value,
            DB::table('commercial_subscriptions')->where('id', $paid->value)->value('state'));
        self::assertSame($replacement->termsFingerprint(), DB::table('commercial_subscriptions')
            ->where('id', $paid->value)->value('accepted_terms_fingerprint'));
        self::assertSame($paid->value, $conversionStore->scheduleTrialConversion(
            $conversion, $actor, 'replay accepted Trial conversion',
        )->value);
        self::assertSame(1, DB::table('commercial_subscriptions')->where('replaces_subscription_id', $trial->value)->count());
    }

    public function test_trial_conversion_can_immediately_activate_distinct_paid_terms_atomically_and_replay_exactly(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $trial = $store->createPending($this->definition(), $actor, 'create Trial for immediate conversion');
        $store->transition($trial, 1, CommercialSubscriptionState::Trial, $actor, 'activate Trial for immediate conversion');
        $this->publishPaidOfferDefinitions($actor);
        $effectiveAt = new DateTimeImmutable('2028-06-01T00:00:00Z');
        $selection = $this->paidOfferSelection($effectiveAt);
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $selection->snapshot(),
            $effectiveAt,
            new DateTimeImmutable('2029-06-01T00:00:00Z'),
        );
        $acceptanceVerifier = new class implements CommercialTrialConversionAcceptanceEvidenceVerifier
        {
            public int $calls = 0;

            public function verify(CommercialTrialConversionAcceptanceBinding $binding): void
            {
                $this->calls++;
            }
        };
        $activationVerifier = new AcceptingCommercialSubscriptionActivationEvidenceVerifier;
        $capacityVerifier = new AcceptingCommercialTrialConversionCapacityEvidenceVerifier;
        $conversionStore = CommercialSubscriptionTestSupport::store(
            $this,
            trialConversionVerifier: $acceptanceVerifier,
            activationVerifier: $activationVerifier,
            trialConversionCapacityVerifier: $capacityVerifier,
        );
        $conversion = new CommercialTrialConversionDefinition($trial, 2, $replacement, $selection,
            'acceptance:immediate-paid-v1');

        $paid = $conversionStore->convertTrialImmediately(
            $conversion,
            $actor,
            'convert accepted Trial immediately',
            'capacity.evidence.paid-v1',
            'activation.condition.paid-v1',
            'activation.evidence.paid-v1',
        );

        self::assertSame(CommercialSubscriptionState::Expired->value,
            DB::table('commercial_subscriptions')->where('id', $trial->value)->value('state'));
        self::assertSame(CommercialSubscriptionState::Active->value,
            DB::table('commercial_subscriptions')->where('id', $paid->value)->value('state'));
        self::assertSame($trial->value,
            DB::table('commercial_subscriptions')->where('id', $paid->value)->value('replaces_subscription_id'));
        self::assertSame($replacement->termsFingerprint(),
            DB::table('commercial_subscriptions')->where('id', $paid->value)->value('accepted_terms_fingerprint'));
        $trialConversionSnapshot = DB::table('commercial_subscription_history')
            ->where('subscription_id', $trial->value)->where('revision', 3)->value('snapshot');
        self::assertIsString($trialConversionSnapshot);
        $trialConversionEvidence = json_decode($trialConversionSnapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($trialConversionEvidence);
        self::assertSame('immediate_paid_conversion', $trialConversionEvidence['event'] ?? null);
        self::assertSame('2029-01-01T00:00:00+00:00', $trialConversionEvidence['previous_effective_until'] ?? null);
        self::assertSame('2028-06-01T00:00:00+00:00', $trialConversionEvidence['effective_until'] ?? null);
        self::assertSame('capacity.evidence.paid-v1', $trialConversionEvidence['capacity_evidence_reference'] ?? null);
        self::assertSame(1, count($capacityVerifier->bindings));
        self::assertSame('capacity.evidence.paid-v1', $capacityVerifier->bindings[0]->capacityEvidenceReference);
        self::assertSame(1, count($activationVerifier->bindings));
        self::assertSame('activation.evidence.paid-v1', $activationVerifier->bindings[0]->evidenceReference);
        self::assertSame($paid->value, $conversionStore->convertTrialImmediately(
            $conversion,
            $actor,
            'replay immediate Trial conversion',
            'capacity.evidence.paid-v1',
            'activation.condition.paid-v1',
            'activation.evidence.paid-v1',
        )->value);
        self::assertSame(2, $acceptanceVerifier->calls);
        self::assertSame(1, count($activationVerifier->bindings));
        self::assertSame(1, DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $trial->value)->count());
    }

    public function test_immediate_trial_conversion_rolls_back_when_activation_evidence_is_unavailable(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $trial = $store->createPending($this->definition(), $actor, 'create Trial for fail-closed conversion');
        $store->transition($trial, 1, CommercialSubscriptionState::Trial, $actor,
            'activate Trial for fail-closed conversion');
        $this->publishPaidOfferDefinitions($actor);
        $effectiveAt = new DateTimeImmutable('2028-06-01T00:00:00Z');
        $selection = $this->paidOfferSelection($effectiveAt);
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $selection->snapshot(),
            $effectiveAt,
            new DateTimeImmutable('2029-06-01T00:00:00Z'),
        );
        $acceptanceVerifier = new class implements CommercialTrialConversionAcceptanceEvidenceVerifier
        {
            public function verify(CommercialTrialConversionAcceptanceBinding $binding): void {}
        };
        $conversion = new CommercialTrialConversionDefinition($trial, 2, $replacement, $selection,
            'acceptance:immediate-paid-fail-closed');
        try {
            CommercialSubscriptionTestSupport::store(
                $this,
                trialConversionVerifier: $acceptanceVerifier,
                activationVerifier: new AcceptingCommercialSubscriptionActivationEvidenceVerifier,
            )->convertTrialImmediately(
                $conversion,
                $actor,
                'deny immediate conversion without capacity evidence',
                'capacity.evidence.unavailable',
                'activation.condition.paid-v1',
                'activation.evidence.paid-v1',
            );
            self::fail('Immediate conversion proceeded without verified capacity evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial Trial conversion capacity verification is unavailable.', $exception->getMessage());
        }
        $capacityVerifier = new AcceptingCommercialTrialConversionCapacityEvidenceVerifier;
        try {
            CommercialSubscriptionTestSupport::store(
                $this,
                trialConversionVerifier: $acceptanceVerifier,
                activationVerifier: new FailClosedCommercialSubscriptionActivationEvidenceVerifier,
                trialConversionCapacityVerifier: $capacityVerifier,
            )->convertTrialImmediately(
                $conversion,
                $actor,
                'deny immediate conversion without activation evidence',
                'capacity.evidence.paid-v1',
                'activation.condition.paid-v1',
                'activation.evidence.unavailable',
            );
            self::fail('Immediate conversion activated paid terms without verified activation evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription activation verification is unavailable.', $exception->getMessage());
        }
        self::assertSame(CommercialSubscriptionState::Trial->value,
            DB::table('commercial_subscriptions')->where('id', $trial->value)->value('state'));
        self::assertSame(2, DB::table('commercial_subscriptions')->where('id', $trial->value)->value('revision'));
        self::assertSame(0, DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $trial->value)->count());
    }

    public function test_trial_conversion_fails_closed_without_acceptance_verifier_and_rejects_overlap(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $trial = $store->createPending($this->definition(), $actor, 'create Trial without conversion verifier');
        $store->transition($trial, 1, CommercialSubscriptionState::Trial, $actor, 'activate Trial without conversion verifier');
        $this->publishPaidOfferDefinitions($actor);
        $selection = $this->paidOfferSelection();
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $selection->snapshot(),
            new DateTimeImmutable('2029-01-01T00:00:00Z'),
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $conversion = new CommercialTrialConversionDefinition($trial, 2, $replacement, $selection, 'acceptance:paid-v2');

        try {
            $store->scheduleTrialConversion($conversion, $actor, 'reject conversion without evidence verifier');
            self::fail('Trial conversion proceeded without an acceptance verifier.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial Trial conversion acceptance verification is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_subscriptions')->where('replaces_subscription_id', $trial->value)->count());

        $verifier = new class implements CommercialTrialConversionAcceptanceEvidenceVerifier
        {
            public int $calls = 0;

            public function verify(CommercialTrialConversionAcceptanceBinding $binding): void
            {
                $this->calls++;
            }
        };
        $overlappingReplacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            $selection->snapshot(),
            new DateTimeImmutable('2028-12-31T23:59:59Z'),
            new DateTimeImmutable('2029-12-31T23:59:59Z'),
        );
        $overlapping = new CommercialTrialConversionDefinition($trial, 2, $overlappingReplacement, $selection,
            'acceptance:paid-v2');
        try {
            CommercialSubscriptionTestSupport::store($this, trialConversionVerifier: $verifier)->scheduleTrialConversion(
                $overlapping, $actor, 'reject overlapping Trial conversion',
            );
            self::fail('An overlapping Trial conversion was scheduled.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial Trial conversion would overlap or use an ineligible Trial.', $exception->getMessage());
        }
        self::assertSame(0, $verifier->calls);
        self::assertSame(0, DB::table('commercial_subscriptions')->where('replaces_subscription_id', $trial->value)->count());

        $this->deniedOperation = 'commercial_subscriptions.convert_trial';
        try {
            CommercialSubscriptionTestSupport::store($this, trialConversionVerifier: $verifier)->scheduleTrialConversion(
                $conversion, $actor, 'reject unauthorized Trial conversion',
            );
            self::fail('An unauthorized Trial conversion was scheduled.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription renewal denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame(1, $verifier->calls);
        self::assertSame(0, DB::table('commercial_subscriptions')->where('replaces_subscription_id', $trial->value)->count());
    }

    public function test_renewal_replay_returns_the_exact_replacement_and_rejects_changed_terms(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $current = $store->createPending($this->definition(), $actor, 'create idempotent renewal source');
        CommercialSubscriptionTestSupport::activate($store, $current, 1, $actor,
            'activate idempotent renewal source');
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            ['price_reference' => 'approved.price.v2', 'policy_reference' => 'approved.policy.v2'],
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        );
        $renewal = $store->scheduleRenewal(new CommercialSubscriptionRenewalDefinition($current, $replacement),
            $actor, 'schedule idempotent renewal');

        $this->deniedOperation = 'commercial_subscriptions.renew';
        try {
            $store->scheduleRenewal(new CommercialSubscriptionRenewalDefinition($current, $replacement), $actor,
                'deny renewal replay');
            self::fail('An unauthorized subscription renewal replay returned the existing replacement.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial subscription renewal denied.', $exception->getMessage());
        }
        $this->deniedOperation = null;
        self::assertSame($renewal->value, $store->scheduleRenewal(
            new CommercialSubscriptionRenewalDefinition($current, $replacement), $actor,
            'replay idempotent renewal',
        )->value);
        self::assertSame(1, DB::table('commercial_subscriptions')
            ->where('replaces_subscription_id', $current->value)->count());

        $changed = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:customer-1',
            'customer.base',
            1,
            ['price_reference' => 'approved.price.v3', 'policy_reference' => 'approved.policy.v3'],
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
        );
        $this->expectExceptionMessage('renewal idempotency key conflicts');
        $store->scheduleRenewal(new CommercialSubscriptionRenewalDefinition($current, $changed), $actor,
            'reject changed renewal replay');
    }

    public function test_inactive_product_sale_state_does_not_decide_renewal_eligibility(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $current = $store->createPending($this->definition(), $actor, 'create current subscription');
        CommercialSubscriptionTestSupport::activate($store, $current, 1, $actor, 'activate current subscription');
        $productId = DB::table('commercial_catalogues')->where('stable_reference', 'customer.base')->value('id');
        self::assertIsString($productId);
        (new CommercialCatalogueDefinitionStore($this))->transitionCatalogue(CanonicalIdentifier::fromString($productId),
            CommercialCatalogueRecordState::Inactive, $actor, 'stop new sales before accepted renewal');

        $renewal = $store->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
            $current,
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer,
                'organization:customer-1',
                'commercial-account:customer-1',
                'customer.base',
                1,
                ['price_reference' => 'approved.price.v2', 'policy_reference' => 'approved.policy.v2'],
                new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-01T00:00:00+00:00'),
            ),
        ), $actor, 'renew under separately accepted terms');

        self::assertSame($current->value, DB::table('commercial_subscriptions')
            ->where('id', $renewal->value)->value('replaces_subscription_id'));
    }

    public function test_rejects_a_renewal_that_overlaps_the_current_term(): void
    {
        [$actor, $store] = $this->storeWithActiveProduct();
        $current = $store->createPending($this->definition(), $actor, 'create current subscription');
        CommercialSubscriptionTestSupport::activate($store, $current, 1, $actor, 'activate current subscription');

        $this->expectExceptionMessage('overlap');
        $store->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
            $current,
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer,
                'organization:customer-1',
                'commercial-account:customer-1',
                'customer.base',
                1,
                ['price_reference' => 'approved.price.v2'],
                new DateTimeImmutable('2028-06-01T00:00:00+00:00'),
                new DateTimeImmutable('2029-06-06T00:00:00+00:00'),
            ),
        ), $actor, 'reject overlapping renewal');
    }

    public function test_renewal_cannot_overlap_an_active_accepted_grace_window(): void
    {
        $this->travelTo(new DateTimeImmutable('2029-01-02T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $current = $store->createPending($this->definition(), $actor, 'create Grace renewal source');
        CommercialSubscriptionTestSupport::activate($store, $current, 1, $actor, 'activate Grace renewal source');
        $store->transition($current, 2, CommercialSubscriptionState::GracePeriod, $actor, 'enter accepted Grace window');

        $this->expectExceptionMessage('overlap');
        $store->scheduleRenewal(new CommercialSubscriptionRenewalDefinition(
            $current,
            new CommercialSubscriptionDefinition(
                CommercialSubscriptionFamily::Customer,
                'organization:customer-1',
                'commercial-account:customer-1',
                'customer.base',
                1,
                ['terms_reference' => 'approved.terms.renewal'],
                new DateTimeImmutable('2029-01-05T00:00:00+00:00'),
                new DateTimeImmutable('2030-01-05T00:00:00+00:00'),
            ),
        ), $actor, 'reject renewal during current Grace window');
    }

    /** @return array{CanonicalIdentifier,CommercialSubscriptionStore} */
    private function storeWithActiveProduct(): array
    {
        $actor = CanonicalIdentifier::generate();
        $catalogue = new CommercialCatalogueDefinitionStore($this);
        $capacityVersion = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Capacity, 'capacity.users', 1,
            ['kind' => 'client', 'measurement_reference' => 'measurement.users',
                'reservation_reference' => 'users.fixture', 'restriction_references' => []],
        ), $actor, 'register initial user capacity');
        $catalogue->transitionVersion($capacityVersion, 1, CommercialCatalogueVersionState::Published,
            $actor, 'publish initial user capacity');
        $capacityCatalogueValue = DB::table('commercial_catalogues')
            ->where('stable_reference', 'capacity.users')->value('id');
        self::assertIsString($capacityCatalogueValue);
        $capacityCatalogue = CanonicalIdentifier::fromString($capacityCatalogueValue);
        $catalogue->transitionCatalogue($capacityCatalogue, CommercialCatalogueRecordState::Active,
            $actor, 'activate initial user capacity');
        $version = $catalogue->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::Product, 'customer.base', 1,
            ['family' => 'customer', 'module_references' => [], 'entitlement_references' => [],
                'capacity_references' => ['capacity.users'], 'compatibility_references' => [], 'allowed_addon_types' => [],
                'restriction_references' => [], 'override_references' => []],
        ), $actor, 'register subscription product');
        $catalogue->transitionVersion($version, 1, CommercialCatalogueVersionState::Published, $actor, 'publish subscription product');
        $catalogueIdValue = DB::table('commercial_catalogues')->where('stable_reference', 'customer.base')->value('id');
        self::assertIsString($catalogueIdValue);
        $catalogueId = CanonicalIdentifier::fromString($catalogueIdValue);
        $catalogue->transitionCatalogue($catalogueId, CommercialCatalogueRecordState::Active, $actor, 'activate subscription product');
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:customer-1', 'main-portal:direct',
        ), $actor, 'register customer subscription account');

        return [$actor, CommercialSubscriptionTestSupport::store($this)];
    }

    private function definition(): CommercialSubscriptionDefinition
    {
        return new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1', 'commercial-account:customer-1', 'customer.base', 1,
            ['price_reference' => 'approved.price.v1', 'policy_reference' => 'approved.policy.v1',
                'terms_reference' => 'approved.terms.v1', 'trial_entitlement_references' => [],
                'grace_entitlement_references' => [], 'grace_effective_from' => '2029-01-02T00:00:00Z',
                'grace_effective_until' => '2029-01-08T00:00:00Z', 'trial_grace_allowed' => true],
            new DateTimeImmutable('2028-01-01T00:00:00+00:00'),
            new DateTimeImmutable('2029-01-01T00:00:00+00:00'),
        );
    }

    private function paidOfferSelection(?DateTimeImmutable $effectiveAt = null): CommercialOfferSelection
    {
        return (new CommercialOfferResolver)->resolve(
            'provider.main', 'customer.base', 1, 'main.portal', 'customer.standard', 'terms.provider.v1',
            $effectiveAt ?? new DateTimeImmutable('2029-01-01T00:00:00Z'),
        );
    }

    public function test_provider_migration_acceptance_is_exact_and_unavailable_without_authoritative_evidence_adapter(): void
    {
        $selection = $this->paidOfferSelection(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer,
            'organization:customer-1',
            'commercial-account:provider-target',
            'customer.base',
            1,
            $selection->snapshot(),
            new DateTimeImmutable('2029-01-01T00:00:00Z'),
            new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $binding = new CommercialSubscriptionProviderMigrationAcceptanceBinding(
            CanonicalIdentifier::generate(),
            4,
            'commercial-account:source',
            hash('sha256', 'source-terms'),
            $replacement,
            $selection,
            CanonicalIdentifier::generate(),
            'migration.acceptance.v1',
        );

        self::assertSame('commercial-account:provider-target', $binding->toArray()['target_commercial_account_reference']);
        self::assertSame($replacement->termsFingerprint(), $binding->toArray()['target_terms_fingerprint']);
        self::assertSame('migration.acceptance.v1', $binding->toArray()['acceptance_reference']);
        $this->expectException(InvalidArgumentException::class);
        (new FailClosedCommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier)->verify($binding);
    }

    public function test_provider_migration_schedules_separately_accepted_target_account_terms(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $source = $store->createPending($this->definition(), $actor, 'create migration source subscription');
        CommercialSubscriptionTestSupport::activate($store, $source, 1, $actor, 'activate migration source subscription');
        $this->publishPaidOfferDefinitions($actor);
        $selection = $this->paidOfferSelection(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:provider-target', 'main.portal',
        ), $actor, 'register migration target commercial account');
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:customer-1',
            'commercial-account:provider-target', 'customer.base', 1, $selection->snapshot(),
            new DateTimeImmutable('2029-01-01T00:00:00Z'), new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $verifier = new class implements CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier
        {
            public ?CommercialSubscriptionProviderMigrationAcceptanceBinding $binding = null;

            public function verify(CommercialSubscriptionProviderMigrationAcceptanceBinding $binding): void
            {
                $this->binding = $binding;
            }
        };
        $migrationStore = new CommercialSubscriptionStore($this, providerMigrationVerifier: $verifier);
        $migration = $migrationStore->scheduleProviderMigration(new CommercialSubscriptionProviderMigrationDefinition(
            $source, 2, $replacement, $selection, 'migration.acceptance.v1',
        ), $actor, 'schedule accepted provider migration terms');

        self::assertNotNull($verifier->binding);
        self::assertSame($source->value, $verifier->binding->sourceSubscription->value);
        self::assertSame('commercial-account:provider-target', DB::table('commercial_subscriptions')
            ->where('id', $migration->value)->value('commercial_account_reference'));
        self::assertSame(CommercialSubscriptionState::PendingActivation->value,
            DB::table('commercial_subscriptions')->where('id', $migration->value)->value('state'));
        self::assertSame($source->value, DB::table('commercial_subscriptions')->where('id', $migration->value)
            ->value('replaces_subscription_id'));
    }

    public function test_provider_migration_cutover_expires_source_and_activates_target_atomically(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $source = $store->createPending($this->definition(), $actor, 'create cutover migration source');
        CommercialSubscriptionTestSupport::activate($store, $source, 1, $actor, 'activate cutover migration source');
        $this->publishPaidOfferDefinitions($actor);
        $selection = $this->paidOfferSelection(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        (new CommercialAccountStore($this))->register(new CommercialAccountDefinition(
            'commercial-account:provider-target', 'main.portal',
        ), $actor, 'register cutover migration target account');
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:customer-1',
            'commercial-account:provider-target', 'customer.base', 1, $selection->snapshot(),
            new DateTimeImmutable('2029-01-01T00:00:00Z'), new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $acceptanceVerifier = new class implements CommercialSubscriptionProviderMigrationAcceptanceEvidenceVerifier
        {
            public function verify(CommercialSubscriptionProviderMigrationAcceptanceBinding $binding): void {}
        };
        $migrationStore = new CommercialSubscriptionStore($this, providerMigrationVerifier: $acceptanceVerifier);
        $target = $migrationStore->scheduleProviderMigration(new CommercialSubscriptionProviderMigrationDefinition(
            $source, 2, $replacement, $selection, 'migration.acceptance.cutover',
        ), $actor, 'schedule accepted provider migration terms');

        $this->travelTo(new DateTimeImmutable('2029-01-01T00:00:00Z'));
        $sourceRow = DB::table('commercial_subscriptions')->where('id', $source->value)->first();
        $targetRow = DB::table('commercial_subscriptions')->where('id', $target->value)->first();
        self::assertNotNull($sourceRow);
        self::assertNotNull($targetRow);
        $cutoverVerifier = new class implements CommercialSubscriptionProviderMigrationCutoverEvidenceVerifier
        {
            public ?CommercialSubscriptionProviderMigrationCutoverBinding $binding = null;

            public function verify(CommercialSubscriptionProviderMigrationCutoverBinding $binding): void
            {
                $this->binding = $binding;
            }
        };
        $activation = new CommercialSubscriptionActivationBinding(
            $target, 1, $replacement, $actor, 'migration.activation.condition', 'migration.activation.evidence',
            providerMigrationCutover: new CommercialSubscriptionProviderMigrationCutoverBinding(
                $source, 2, 'commercial-account:customer-1', $sourceRow->accepted_terms_fingerprint,
                $target, 1, 'commercial-account:provider-target', $targetRow->accepted_terms_fingerprint,
                CanonicalIdentifier::generate(), 'migration:continuity-proof', 'migration:outcome-proof',
                'migration.acceptance.cutover', new DateTimeImmutable('2029-01-01T00:00:00Z'), $actor,
            ),
        );
        try {
            (new CommercialSubscriptionStore($this,
                activationVerifier: new AcceptingCommercialSubscriptionActivationEvidenceVerifier))
                ->transition($target, 1, CommercialSubscriptionState::Active, $actor,
                    'reject cutover without verified migration outcome', activationEvidence: $activation);
            self::fail('Commercial provider cutover without migration outcome evidence succeeded.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial provider migration cutover verification is unavailable.', $exception->getMessage());
        }
        self::assertSame(CommercialSubscriptionState::Active->value,
            DB::table('commercial_subscriptions')->where('id', $source->value)->value('state'));
        self::assertSame(CommercialSubscriptionState::PendingActivation->value,
            DB::table('commercial_subscriptions')->where('id', $target->value)->value('state'));
        $cutoverStore = new CommercialSubscriptionStore(
            $this, activationVerifier: new AcceptingCommercialSubscriptionActivationEvidenceVerifier,
            providerMigrationCutoverVerifier: $cutoverVerifier,
        );
        $cutoverStore->transition($target, 1, CommercialSubscriptionState::Active, $actor,
            'apply authorized provider migration cutover', activationEvidence: $activation);

        self::assertNotNull($cutoverVerifier->binding);
        self::assertSame(CommercialSubscriptionState::Expired->value,
            DB::table('commercial_subscriptions')->where('id', $source->value)->value('state'));
        self::assertSame(CommercialSubscriptionState::Active->value,
            DB::table('commercial_subscriptions')->where('id', $target->value)->value('state'));
        self::assertDatabaseHas('commercial_subscription_history', [
            'subscription_id' => $source->value,
            'to_state' => CommercialSubscriptionState::Expired->value,
        ]);
    }

    public function test_provider_migration_rejects_overlapping_target_terms_without_creating_a_successor(): void
    {
        $this->travelTo(new DateTimeImmutable('2028-06-01T00:00:00Z'));
        [$actor, $store] = $this->storeWithActiveProduct();
        $source = $store->createPending($this->definition(), $actor, 'create overlap migration source');
        CommercialSubscriptionTestSupport::activate($store, $source, 1, $actor, 'activate overlap migration source');
        $this->publishPaidOfferDefinitions($actor);
        $selection = $this->paidOfferSelection(new DateTimeImmutable('2028-12-01T00:00:00Z'));
        $replacement = new CommercialSubscriptionDefinition(
            CommercialSubscriptionFamily::Customer, 'organization:customer-1',
            'commercial-account:provider-target', 'customer.base', 1, $selection->snapshot(),
            new DateTimeImmutable('2028-12-01T00:00:00Z'), new DateTimeImmutable('2029-12-01T00:00:00Z'),
        );

        try {
            $store->scheduleProviderMigration(new CommercialSubscriptionProviderMigrationDefinition(
                $source, 2, $replacement, $selection, 'migration.acceptance.overlap',
            ), $actor, 'reject overlapping provider migration');
            self::fail('Overlapping provider migration terms were scheduled.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Commercial provider migration would overlap accepted source terms.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('commercial_subscriptions')->where('replaces_subscription_id', $source->value)->count());
    }

    private function publishPaidOfferDefinitions(CanonicalIdentifier $actor): void
    {
        $store = new CommercialCatalogueDefinitionStore($this);
        $price = $store->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::PriceBook, 'price.trial-conversion.v1', 1,
            ['product_reference' => 'customer.base', 'product_version' => 1,
                'commercial_context_reference' => 'main.portal', 'prices' => [[
                    'price_reference' => 'price.paid-v1', 'currency' => 'INR', 'amount_minor' => 1500,
                    'billing_interval_reference' => 'monthly', 'eligibility_reference' => 'customer.standard',
                    'valid_from' => '2028-01-01T00:00:00+00:00', 'valid_until' => '2030-01-01T00:00:00+00:00',
                ]]],
        ), $actor, 'register paid Trial conversion price');
        $store->transitionVersion($price, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish paid Trial conversion price');
        $priceCatalogue = $this->catalogueId('price.trial-conversion.v1');
        $store->transitionCatalogue($priceCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate paid Trial conversion price');

        $agreement = new CommercialProviderAgreementDefinition(
            'provider.main', CommercialPolicyModel::DirectSales, ['customer.base'], ['terms.provider.v1'],
            'portal.seller', 'portal.issuer', 'portal.collector', 'provider.beneficiary', 'INR',
            new DateTimeImmutable('2028-01-01T00:00:00Z'), new DateTimeImmutable('2030-01-01T00:00:00Z'),
        );
        $agreementVersion = $store->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::ProviderAgreement, 'agreement.trial-conversion.v1', 1,
            $agreement->toArray(),
        ), $actor, 'register paid Trial conversion agreement');
        $store->transitionVersion($agreementVersion, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish paid Trial conversion agreement');
        $agreementCatalogue = $this->catalogueId('agreement.trial-conversion.v1');
        $store->transitionCatalogue($agreementCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate paid Trial conversion agreement');

        $policy = $store->registerDraft(new CommercialCatalogueDefinition(
            CommercialCatalogueRecordType::CommercialPolicy, 'policy.trial-conversion.v1', 1,
            ['model' => CommercialPolicyModel::DirectSales->value,
                'product_references' => ['customer.base'],
                'provider_agreement_references' => ['agreement.trial-conversion.v1'],
                'eligibility_references' => ['customer.standard'],
                'term_references' => ['terms.provider.v1']],
        ), $actor, 'register paid Trial conversion policy');
        $store->transitionVersion($policy, 1, CommercialCatalogueVersionState::Published, $actor,
            'publish paid Trial conversion policy');
        $policyCatalogue = $this->catalogueId('policy.trial-conversion.v1');
        $store->transitionCatalogue($policyCatalogue, CommercialCatalogueRecordState::Active, $actor,
            'activate paid Trial conversion policy');
    }

    private function catalogueId(string $reference): CanonicalIdentifier
    {
        $value = DB::table('commercial_catalogues')->where('stable_reference', $reference)->value('id');
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException('Commercial test catalogue identity is unavailable.');
        }

        return CanonicalIdentifier::fromString($value);
    }
}
