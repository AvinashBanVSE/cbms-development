<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationPlan;
use InvalidArgumentException;

/** Exact onboarding operation and immutable offer facts accepted by the creator. */
final readonly class CommercialInitialOfferAcceptanceBinding
{
    /** @var list<CommercialCapacityVersionBinding> */
    public array $capacityBindings;

    /** @param array<array-key,mixed> $capacityBindings */
    public function __construct(
        public string $attemptReference,
        public TrustedContext $actor,
        public CreationPlan $plan,
        public CommercialInitialOffer $offer,
        array $capacityBindings,
    ) {
        if (! array_is_list($capacityBindings)) {
            throw new InvalidArgumentException('Initial commercial Capacity bindings are unavailable.');
        }
        $normalized = [];
        foreach ($capacityBindings as $binding) {
            if (! $binding instanceof CommercialCapacityVersionBinding) {
                throw new InvalidArgumentException('Initial commercial Capacity bindings are unavailable.');
            }
            $normalized[] = $binding;
        }
        $this->capacityBindings = $normalized;
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $terms = $this->offer->subscription;

        return [
            'attempt_reference' => $this->attemptReference,
            'creation_operation' => $this->plan->operation(),
            'actor_reference' => $this->actor->actor->value,
            'account_reference' => $this->actor->account->value,
            'actor_kind' => $this->actor->kind,
            'actor_context_reference' => $this->actor->context->value,
            'business_reference' => $this->plan->business->value,
            'business_kind' => $this->plan->kind->value,
            'family' => $terms->family->value,
            'commercial_account_reference' => $terms->commercialAccountReference,
            'provider_reference' => $this->offer->provider?->value,
            'commercial_context_reference' => $this->offer->commercialContext,
            'provider_agreement_reference' => $this->offer->providerAgreementReference,
            'provider_agreement_version' => $this->offer->providerAgreementVersion,
            'product_reference' => $terms->productReference,
            'product_version' => $terms->productVersion,
            'terms_fingerprint' => $terms->termsFingerprint(),
            'activation_state' => $this->offer->activation->value,
            'regular_offer' => $this->offer->regularOfferSelection?->snapshot(),
            'effective_from' => CommercialInstant::encode($terms->effectiveFrom),
            'effective_until' => $terms->effectiveUntil === null
                ? null : CommercialInstant::encode($terms->effectiveUntil),
            'acceptance_reference' => $this->offer->acceptanceReference,
            'activation_evidence' => $this->offer->activationEvidence,
            'configuration_reference' => $this->offer->configurationReference,
            'configuration_version' => $this->offer->configurationVersion,
            'user_capacity_reference' => $this->offer->capacity->user,
            'provider_customer_capacity_reference' => $this->offer->capacity->providerCustomer,
            'reservation_seconds' => $this->offer->reservationSeconds,
            'capacity_bindings' => array_map(
                static fn (CommercialCapacityVersionBinding $binding): array => $binding->toArray(),
                $this->capacityBindings,
            ),
        ];
    }
}
