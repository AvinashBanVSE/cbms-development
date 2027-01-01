<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\CapacityReservation;
use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationCapacity;
use App\Application\Provisioning\CreationPlan;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** AR-01/04 participant for the pre-account step of AtomicCreationContract. */
final readonly class CommercialInitialProvisioning
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private CapacityReservation $reservations,
        private CommercialInitialOfferAcceptanceEvidenceVerifier $acceptanceVerifier = new FailClosedCommercialInitialOfferAcceptanceEvidenceVerifier,
    ) {}

    /**
     * Only the owning commercial configuration reader supplies eligible offers.
     * A selected regular arrangement takes precedence. Never substitute a Trial
     * after a selected arrangement fails validation or authorization.
     *
     * @param  array<array-key,CommercialInitialOffer>  $eligibleTrials
     */
    public function establish(TrustedContext $actor, CreationPlan $plan, string $attempt,
        ?CommercialInitialOffer $regular, array $eligibleTrials, string $reason): CreationCapacity
    {
        $this->requireReason($reason);
        if (DB::transactionLevel() < 1 || $plan->kind->isUnit() || $plan->accountBinding === null
            || $plan->profile === null || $actor->purpose !== 'provisioning'
            || $actor->actor->value !== $actor->account->value || ! $plan->permitsCreator($actor->kind, $actor->context)) {
            throw new InvalidArgumentException('Initial commercial creation context is unavailable.');
        }
        if ($plan->selectedRegularCommercialOffer?->binding() !== $regular?->binding()) {
            throw new InvalidArgumentException('Initial selected commercial offer binding is unavailable.');
        }
        if ($regular === null && (! array_is_list($eligibleTrials) || count($eligibleTrials) !== 1)) {
            throw new InvalidArgumentException('Initial Trial selection is missing or ambiguous.');
        }
        $offer = $regular ?? $eligibleTrials[0];
        $target = $regular === null ? CommercialSubscriptionState::Trial : CommercialSubscriptionState::Active;
        $family = $plan->kind === BusinessKind::Provider
            ? CommercialSubscriptionFamily::ServiceProvider : CommercialSubscriptionFamily::Customer;
        $provider = $actor->kind === 'provider' ? $actor->context : $plan->selectedProvider;
        $definition = $offer->subscription;
        if ($offer->activation !== $target || $definition->family !== $family
            || $definition->subjectReference !== $plan->business->value
            || $offer->provider?->value !== $provider?->value
            || ($offer->capacity->providerCustomer !== null) !== ($provider !== null)) {
            throw new InvalidArgumentException('Initial commercial offering does not match the creation plan.');
        }
        $acceptance = $plan->commercialAcceptance;
        if ($acceptance === null || $acceptance->acceptanceReference !== $offer->acceptanceReference
            || $acceptance->activationEvidence !== $offer->activationEvidence) {
            throw new InvalidArgumentException('Initial commercial acceptance evidence is unavailable.');
        }

        return DB::transaction(function () use ($actor, $plan, $attempt, $offer, $definition, $target, $provider, $reason): CreationCapacity {
            SecurityChangeFence::acquire();
            [$product, $capacityBindings, $productVersionId] = $this->assertPublishedCapacityBindings(
                $definition, $offer->capacity, $provider,
            );
            if ($target === CommercialSubscriptionState::Trial) {
                (new CommercialTrialEntitlementValidator)->assertEligible(
                    $definition->acceptedTerms, $product, $productVersionId,
                );
            } else {
                (new CommercialInitialOfferResolver)->assertSelectedRegular($offer);
            }
            if (DB::table('execution_attempts')->where('id', $attempt)->where('owner', 'business-identity')
                ->where('operation', $plan->operation())->where('context_key', $actor->context->value)
                ->where('request_binding', $plan->binding($actor))->where('status', 'pending')->lockForUpdate()->first() === null
                || DB::table('business_entities')->where('id', $plan->business->value)->where('kind', $plan->kind->value)
                    ->where('state', 'Draft')->where('version', 1)->lockForUpdate()->first() === null) {
                throw new InvalidArgumentException('Initial commercial operation is unavailable.');
            }
            if ($plan->kind === BusinessKind::Organization && DB::table('service_provider_relationships')
                ->where('organization_id', $plan->business->value)->where('provider_kind', $provider === null ? 'main' : 'sub')
                ->where('sub_portal_id', $provider?->value)->where('version', 1)
                ->whereRaw('effective_at <= clock_timestamp()')->sharedLock()->first() === null) {
                throw new InvalidArgumentException('Initial commercial provider relationship is unavailable.');
            }
            $now = CarbonImmutable::now();
            if ($definition->effectiveFrom > $now || ($definition->effectiveUntil !== null && $definition->effectiveUntil <= $now)
                || DB::table('commercial_subscriptions')->where('family', $definition->family->value)
                    ->where('subject_reference', $definition->subjectReference)->exists()
                || ! DB::table('commercial_accounts')->where('stable_reference', $definition->commercialAccountReference)
                    ->where('provider_context_reference', $offer->commercialContext)->exists()) {
                throw new InvalidArgumentException('Initial subscription is unavailable.');
            }
            $acceptanceBinding = new CommercialInitialOfferAcceptanceBinding(
                $attempt, $actor, $plan, $offer, $capacityBindings,
            );
            $this->acceptanceVerifier->verifyAcceptance($acceptanceBinding);
            $this->authority->verify('commercial_subscriptions.initial_activation', $actor->account, [], [
                'attempt' => $attempt, 'subject' => $definition->subjectReference,
                'account' => $definition->commercialAccountReference, 'provider' => $provider?->value,
                'context' => $offer->commercialContext,
                'provider_agreement' => $offer->providerAgreementReference,
                'provider_agreement_version' => $offer->providerAgreementVersion,
                'family' => $definition->family->value,
                'product' => $definition->productReference, 'version' => $definition->productVersion,
                'terms' => $definition->termsFingerprint(), 'activation' => $target->value,
                'from' => CommercialInstant::encode($definition->effectiveFrom),
                'until' => $definition->effectiveUntil === null ? null : CommercialInstant::encode($definition->effectiveUntil),
                'acceptance' => $offer->acceptanceReference, 'evidence' => $offer->activationEvidence,
                'configuration' => $offer->configurationReference, 'configuration_version' => $offer->configurationVersion,
                'user_pool' => $offer->capacity->user, 'provider_pool' => $offer->capacity->providerCustomer,
                'capacity_bindings' => array_map(
                    static fn (CommercialCapacityVersionBinding $binding): array => $binding->toArray(),
                    $capacityBindings,
                ),
                'seconds' => $offer->reservationSeconds,
            ], $reason);
            $subscriptions = new CommercialSubscriptionStore($this->authority,
                activationVerifier: $this->acceptanceVerifier);
            $subscriptionCapacityBindings = array_values(array_filter(
                $capacityBindings,
                static fn (CommercialCapacityVersionBinding $binding): bool => $binding->productReference === $definition->productReference
                    && $binding->productVersion === $definition->productVersion,
            ));
            $id = $subscriptions->createPending($definition, $actor->account, $reason, $subscriptionCapacityBindings);
            $activationBinding = $target === CommercialSubscriptionState::Active
                ? new CommercialSubscriptionActivationBinding(
                    $id, 1, $definition, $actor->account,
                    $offer->acceptanceReference, $offer->activationEvidence,
                ) : null;
            $subscriptions->transition($id, 1, $target, $actor->account, $reason, $activationBinding);
            $required = [['pool' => $offer->capacity->user, 'subject' => $plan->accountBinding]];
            if ($offer->capacity->providerCustomer !== null) {
                $required[] = ['pool' => $offer->capacity->providerCustomer, 'subject' => $plan->business->value];
            }
            $offer->capacity->assertReserved($actor, $plan, $required);
            foreach ($required as $reservation) {
                if ($reservation['pool'] === null) {
                    throw new InvalidArgumentException('Missing initial capacity.');
                }
                $this->reservations->reserve($reservation['pool'], $reservation['subject'], $attempt, $offer->reservationSeconds);
            }

            $receipt = new CommercialInitialProvisioningReceipt($attempt, $id, $acceptanceBinding);

            return new CreationCapacity($offer->capacity->user, $offer->capacity->providerCustomer,
                $offer->capacity->businessUnit, $receipt);
        });
    }

    /** Verify the exact initial Subscription after account establishment and before Capacity commit. */
    public function assertEstablished(
        TrustedContext $actor,
        CreationPlan $plan,
        CanonicalIdentifier $business,
        string $attempt,
        ?CreationCapacity $capacity,
    ): void {
        if (DB::transactionLevel() < 1 || $business->value !== $plan->business->value
            || $actor->purpose !== 'provisioning' || $actor->actor->value !== $actor->account->value
            || ! $plan->permitsCreator($actor->kind, $actor->context)
            || ! in_array($plan->kind, [BusinessKind::Provider, BusinessKind::Organization], true)) {
            throw new InvalidArgumentException('Initial commercial completion is unavailable.');
        }
        $receipt = $capacity?->initialCommercialReceipt;
        if ($receipt === null || ! $receipt->matches($actor, $plan, $attempt)) {
            throw new InvalidArgumentException('Initial commercial completion binding is unavailable.');
        }

        $row = DB::table('commercial_subscriptions')->where('id', $receipt->subscription->value)
            ->lockForUpdate()->first();
        $definition = $receipt->acceptanceBinding->offer->subscription;
        if ($row === null
            || $this->value($row, 'family') !== $definition->family->value
            || $this->value($row, 'subject_reference') !== $business->value
            || $this->value($row, 'commercial_account_reference') !== $definition->commercialAccountReference
            || $this->value($row, 'product_reference') !== $definition->productReference
            || $this->integerValue($this->value($row, 'product_version')) !== $definition->productVersion
            || ! hash_equals($definition->termsFingerprint(), $this->stringValue(
                $this->value($row, 'accepted_terms_fingerprint'), 'Initial commercial terms fingerprint'))
            || ! $this->acceptedTermsMatch($row, $definition)
            || ! $this->sameInstant($this->value($row, 'effective_from'), $definition->effectiveFrom)
            || ! $this->sameOptionalInstant($this->value($row, 'effective_until'), $definition->effectiveUntil)
            || $this->value($row, 'state') !== $receipt->acceptanceBinding->offer->activation->value
            || $this->integerValue($this->value($row, 'revision')) !== 2
            || $this->value($row, 'actor_reference') !== $actor->account->value) {
            throw new InvalidArgumentException('Exact initial commercial Subscription is unavailable.');
        }

        $this->assertPersistedCapacityBindings(
            $receipt->subscription,
            $definition,
            $receipt->acceptanceBinding->capacityBindings,
        );

        $history = DB::table('commercial_subscription_history')->where('subscription_id', $receipt->subscription->value)
            ->where('revision', 2)->where('from_state', CommercialSubscriptionState::PendingActivation->value)
            ->where('to_state', $receipt->acceptanceBinding->offer->activation->value)
            ->where('actor_reference', $actor->account->value)
            ->sharedLock()->exists();
        $open = DB::table('commercial_subscriptions')->where('family', $definition->family->value)
            ->where('subject_reference', $business->value)->whereIn('state', [
                CommercialSubscriptionState::PendingActivation->value,
                CommercialSubscriptionState::Trial->value,
                CommercialSubscriptionState::Active->value,
                CommercialSubscriptionState::GracePeriod->value,
                CommercialSubscriptionState::Suspended->value,
            ])->sharedLock()->pluck('id')->all();
        if (! $history || count($open) !== 1 || $open[0] !== $receipt->subscription->value) {
            throw new InvalidArgumentException('Initial commercial Subscription completion is unavailable.');
        }
    }

    /** @param list<CommercialCapacityVersionBinding> $acceptedBindings */
    private function assertPersistedCapacityBindings(
        CanonicalIdentifier $subscription,
        CommercialSubscriptionDefinition $definition,
        array $acceptedBindings,
    ): void {
        $expected = array_values(array_filter(
            $acceptedBindings,
            static fn (CommercialCapacityVersionBinding $binding): bool => $binding->productReference === $definition->productReference
                && $binding->productVersion === $definition->productVersion,
        ));
        $count = DB::table('commercial_subscription_capacity_bindings')
            ->where('subscription_id', $subscription->value)->count();
        if ($count !== count($expected)) {
            throw new InvalidArgumentException('Initial commercial Capacity bindings are unavailable.');
        }
        $bindings = new CommercialSubscriptionCapacityBindingStore;
        foreach ($expected as $accepted) {
            [$persisted] = $bindings->forSubscription(
                $subscription,
                $definition->productReference,
                $definition->productVersion,
                $accepted->capacityReference,
            );
            if ($persisted->toArray() !== $accepted->toArray()) {
                throw new InvalidArgumentException('Initial commercial Capacity bindings are unavailable.');
            }
        }
    }

    /** Resolve configured AR-01 Trial terms, then run the same atomic establishment path. */
    public function establishConfiguredTrial(
        TrustedContext $actor,
        CreationPlan $plan,
        string $attempt,
        string $reason,
    ): CreationCapacity {
        $acceptance = $plan->commercialAcceptance
            ?? throw new InvalidArgumentException('Initial commercial acceptance evidence is unavailable.');
        $offer = (new CommercialInitialOfferResolver)->configuredTrial(
            $actor, $plan, $acceptance->acceptanceReference, $acceptance->activationEvidence,
        );

        return $this->establish($actor, $plan, $attempt, null, [$offer], $reason);
    }

    /** Reserve the Organization's existing combined Business Unit capacity for one new unit. */
    public function reserveExistingBusinessUnitCapacity(
        TrustedContext $actor,
        CreationPlan $plan,
        string $attempt,
        string $reason,
    ): CreationCapacity {
        if (DB::transactionLevel() < 1 || ! $plan->kind->isUnit() || $plan->parent === null
            || $plan->profile === null || $actor->purpose !== 'provisioning'
            || $actor->actor->value !== $actor->account->value || ! $plan->permitsCreator($actor->kind, $actor->context)) {
            throw new InvalidArgumentException('Business Unit commercial capacity context is unavailable.');
        }
        $this->requireReason($reason);
        SecurityChangeFence::acquire();
        $parent = DB::table('business_entities')->where('id', $plan->parent->value)
            ->where('kind', BusinessKind::Organization->value)->where('state', 'Active')->sharedLock()->first(['id']);
        $unit = DB::table('business_entities')->where('id', $plan->business->value)
            ->where('kind', $plan->kind->value)->where('parent_organization_id', $plan->parent->value)
            ->where('state', 'Draft')->where('version', 1)->lockForUpdate()->first(['id']);
        $operation = DB::table('execution_attempts')->where('id', $attempt)
            ->where('owner', 'business-identity')->where('operation', $plan->operation())
            ->where('context_key', $actor->context->value)->where('request_binding', $plan->binding($actor))
            ->where('status', 'pending')->lockForUpdate()->first(['id']);
        if ($parent === null || $unit === null || $operation === null) {
            throw new InvalidArgumentException('Exact Business Unit creation context is unavailable.');
        }

        $capacityOwner = new CommercialCapacityReservation($this->reservations);
        $subscription = $capacityOwner->currentSubscription(
            CommercialSubscriptionFamily::Customer, $plan->parent->value,
        );
        $businessUnit = $capacityOwner->definitionForKind(
            $subscription, $plan->parent->value, CommercialCapacityKind::BusinessUnit,
        );
        if ($businessUnit->reservationSeconds === null) {
            throw new InvalidArgumentException('Business Unit capacity reservation validity is unavailable.');
        }

        $user = null;
        if ($plan->reuseAccount === null) {
            $user = $capacityOwner->definitionForKind(
                $subscription, $plan->parent->value, CommercialCapacityKind::Client,
            );
            if ($user->reservationSeconds === null) {
                throw new InvalidArgumentException('User capacity reservation validity is unavailable.');
            }
        }
        $capacity = new CreationCapacity($user?->reservationReference, null, $businessUnit->reservationReference);
        $required = [['pool' => $businessUnit->reservationReference, 'subject' => $plan->business->value]];
        if ($user !== null) {
            $required[] = ['pool' => $user->reservationReference,
                'subject' => $plan->accountBinding ?? throw new InvalidArgumentException('User capacity binding is unavailable.')];
        }
        $capacity->assertReserved($actor, $plan, $required);
        $snapshot = [
            'attempt' => $attempt,
            'parent_organization' => $plan->parent->value,
            'business_unit' => $plan->business->value,
            'business_unit_kind' => $plan->kind->value,
            'subscription_id' => $subscription->value,
            'business_unit_capacity' => $businessUnit->reservationReference,
            'business_unit_reservation_seconds' => $businessUnit->reservationSeconds,
            'user_capacity' => $user?->reservationReference,
            'user_reservation_seconds' => $user?->reservationSeconds,
            'reused_account' => $plan->reuseAccount?->value,
        ];
        $this->authority->verify('commercial_subscriptions.reserve_business_unit_capacity',
            $actor->account, [], $snapshot, $reason);
        foreach ($required as $reservation) {
            $seconds = $reservation['pool'] === $businessUnit->reservationReference
                ? $businessUnit->reservationSeconds : $user?->reservationSeconds;
            if ($seconds === null) {
                throw new InvalidArgumentException('Commercial capacity reservation validity is unavailable.');
            }
            $allocation = $this->reservations->reserve($reservation['pool'], $reservation['subject'], $attempt, $seconds);
            if (! DB::table('capacity_allocations')->where('id', $allocation)
                ->where('pool_key', $reservation['pool'])->where('subject_key', $reservation['subject'])
                ->where('attempt_id', $attempt)->where('state', 'reserved')
                ->whereRaw('expires_at > clock_timestamp()')->exists()) {
                throw new InvalidArgumentException('Business Unit capacity reservation is unavailable.');
            }
        }

        return $capacity;
    }

    /** @return array{CommercialProductDefinition,list<CommercialCapacityVersionBinding>,string} */
    private function assertPublishedCapacityBindings(
        CommercialSubscriptionDefinition $subscription,
        CreationCapacity $capacity,
        ?CanonicalIdentifier $provider,
    ): array {
        $product = DB::table('commercial_catalogue_versions as versions')
            ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
            ->where('catalogues.record_type', CommercialCatalogueRecordType::Product->value)
            ->where('catalogues.stable_reference', $subscription->productReference)
            ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
            ->where('versions.version', $subscription->productVersion)
            ->where('versions.state', CommercialCatalogueVersionState::Published->value)
            ->sharedLock()->first(['versions.id', 'versions.definition']);
        if ($product === null || ! is_string($product->definition)) {
            throw new InvalidArgumentException('Initial commercial product is unavailable.');
        }
        try {
            $decoded = json_decode($product->definition, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new InvalidArgumentException('Initial commercial product is unavailable.', previous: $exception);
        }
        if (! is_array($decoded)) {
            throw new InvalidArgumentException('Initial commercial product is unavailable.');
        }
        $definition = CommercialProductDefinition::fromArray($decoded);
        if ($definition->family !== $subscription->family) {
            throw new InvalidArgumentException('Initial commercial product family is unavailable.');
        }
        $productVersionId = $this->stringValue($product->id, 'Initial commercial product version identity');

        $matches = 0;
        $capacityBindings = [];
        foreach ($definition->capacityReferences as $reference) {
            $capacityVersion = DB::table('commercial_product_capacity_bindings')
                ->where('product_version_id', $productVersionId)
                ->where('capacity_reference', $reference)->sharedLock()->value('capacity_version');
            if ($capacityVersion === null) {
                throw new InvalidArgumentException('Initial commercial Product Capacity binding is unavailable.');
            }
            $row = DB::table('commercial_catalogue_versions as versions')
                ->join('commercial_catalogues as catalogues', 'catalogues.id', '=', 'versions.catalogue_id')
                ->where('catalogues.record_type', CommercialCatalogueRecordType::Capacity->value)
                ->where('catalogues.stable_reference', $reference)
                ->where('catalogues.state', CommercialCatalogueRecordState::Active->value)
                ->where('versions.version', $this->versionNumber($capacityVersion))
                ->where('versions.state', CommercialCatalogueVersionState::Published->value)
                ->sharedLock()->first(['versions.version', 'versions.definition']);
            if ($row === null || ! is_string($row->definition)) {
                throw new InvalidArgumentException('Initial commercial Capacity binding is unavailable.');
            }
            try {
                $capacityDefinition = CommercialCapacityDefinition::fromArray(
                    $this->map(json_decode($row->definition, true, 512, JSON_THROW_ON_ERROR)),
                );
            } catch (\JsonException $exception) {
                throw new InvalidArgumentException('Initial commercial capacity is unavailable.', previous: $exception);
            }
            if ($capacityDefinition->kind === CommercialCapacityKind::Client
                && $capacityDefinition->reservationReference === $capacity->user) {
                $matches++;
            }
            $capacityBindings[] = new CommercialCapacityVersionBinding(
                $subscription->productReference,
                $subscription->productVersion,
                $reference,
                $this->versionNumber($row->version),
                $capacityDefinition->kind,
                $capacityDefinition->reservationReference,
                hash('sha256', $row->definition),
            );
        }
        if ($matches !== 1) {
            throw new InvalidArgumentException('Initial commercial capacity is not uniquely included in the published product.');
        }
        if ($capacity->providerCustomer !== null) {
            if ($provider === null) {
                throw new InvalidArgumentException('Initial Provider customer capacity is unavailable.');
            }
            $reservations = new CommercialCapacityReservation($this->reservations);
            $providerSubscription = $reservations->currentSubscription(
                CommercialSubscriptionFamily::ServiceProvider, $provider->value,
            );
            $capacityBindings[] = $reservations->versionBindingForReservationPool($providerSubscription,
                $capacity->providerCustomer, $provider->value);
        }

        usort($capacityBindings, static fn (CommercialCapacityVersionBinding $left,
            CommercialCapacityVersionBinding $right): int => [$left->productReference, $left->capacityReference]
                <=> [$right->productReference, $right->capacityReference]);

        return [$definition, $capacityBindings, $productVersionId];
    }

    private function versionNumber(mixed $value): int
    {
        if (is_int($value) && $value > 0) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Initial commercial Capacity version is unavailable.');
    }

    /** @return array<string,mixed> */
    private function map(mixed $value): array
    {
        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException('Initial commercial capacity is unavailable.');
        }
        $result = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException('Initial commercial capacity is unavailable.');
            }
            $result[$key] = $item;
        }

        return $result;
    }

    private function value(object $row, string $field): mixed
    {
        return get_object_vars($row)[$field] ?? null;
    }

    private function integerValue(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        throw new InvalidArgumentException('Initial commercial Subscription is unavailable.');
    }

    private function stringValue(mixed $value, string $label): string
    {
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException($label.' is unavailable.');
        }

        return $value;
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || preg_match('//u', $reason) !== 1
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1 || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Initial commercial provisioning reason is unavailable.');
        }
    }

    private function acceptedTermsMatch(object $row, CommercialSubscriptionDefinition $expected): bool
    {
        $encoded = $this->value($row, 'accepted_terms');
        if (! is_string($encoded)) {
            return false;
        }
        try {
            $terms = json_decode($encoded, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (! is_array($terms) || array_is_list($terms)) {
            return false;
        }
        try {
            $actual = new CommercialSubscriptionDefinition($expected->family, $expected->subjectReference,
                $expected->commercialAccountReference, $expected->productReference, $expected->productVersion,
                $this->map($terms), $expected->effectiveFrom, $expected->effectiveUntil);
        } catch (InvalidArgumentException) {
            return false;
        }

        return hash_equals($expected->termsFingerprint(), $actual->termsFingerprint());
    }

    private function sameOptionalInstant(mixed $value, ?\DateTimeImmutable $expected): bool
    {
        return $expected === null ? $value === null : $this->sameInstant($value, $expected);
    }

    private function sameInstant(mixed $value, \DateTimeImmutable $expected): bool
    {
        if ($value instanceof \DateTimeInterface) {
            $actual = \DateTimeImmutable::createFromInterface($value);
        } elseif (is_string($value)) {
            try {
                $actual = new \DateTimeImmutable($value);
            } catch (\Throwable) {
                return false;
            }
        } else {
            return false;
        }

        return $actual->format('U.u') === $expected->format('U.u');
    }
}
