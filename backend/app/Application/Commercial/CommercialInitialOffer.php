<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Provisioning\CreationCapacity;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Current, server-resolved onboarding terms. Never deserialize a client selection into this contract. */
final readonly class CommercialInitialOffer
{
    public function __construct(
        public CommercialSubscriptionDefinition $subscription,
        public CommercialSubscriptionState $activation,
        public ?CanonicalIdentifier $provider,
        public string $commercialContext,
        public CreationCapacity $capacity,
        public int $reservationSeconds,
        public string $acceptanceReference,
        public string $activationEvidence,
        public ?string $configurationReference = null,
        public ?int $configurationVersion = null,
        public ?string $providerAgreementReference = null,
        public ?int $providerAgreementVersion = null,
        public ?CommercialOfferSelection $regularOfferSelection = null,
    ) {
        if (! in_array($activation, [CommercialSubscriptionState::Trial, CommercialSubscriptionState::Active], true)
            || ($activation === CommercialSubscriptionState::Trial && $subscription->effectiveUntil === null)
            || $reservationSeconds < 1 || $capacity->user === null || $capacity->businessUnit !== null) {
            throw new InvalidArgumentException('Initial commercial terms are unavailable.');
        }
        if ($activation === CommercialSubscriptionState::Trial) {
            CommercialSubscriptionEntitlementPolicy::requireReferences($subscription->acceptedTerms,
                'trial_entitlement_references');
        }
        foreach ([$acceptanceReference, $activationEvidence, $commercialContext, $capacity->user] as $reference) {
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $reference)) {
                throw new InvalidArgumentException('Initial commercial reference is unavailable.');
            }
        }
        if (($configurationReference === null) !== ($configurationVersion === null)
            || ($configurationReference !== null
                && preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $configurationReference) !== 1)
            || ($configurationVersion !== null && $configurationVersion < 1)
            || (($provider === null) !== ($providerAgreementReference === null))
            || (($providerAgreementReference === null) !== ($providerAgreementVersion === null))
            || ($providerAgreementReference !== null
                && preg_match('/^[a-z][a-z0-9_.-]{0,149}$/D', $providerAgreementReference) !== 1)
            || ($providerAgreementVersion !== null && $providerAgreementVersion < 1)) {
            throw new InvalidArgumentException('Initial commercial configuration binding is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function binding(): array
    {
        return [
            'family' => $this->subscription->family->value,
            'subject_reference' => $this->subscription->subjectReference,
            'commercial_account_reference' => $this->subscription->commercialAccountReference,
            'product_reference' => $this->subscription->productReference,
            'product_version' => $this->subscription->productVersion,
            'terms_fingerprint' => $this->subscription->termsFingerprint(),
            'effective_from' => CommercialInstant::encode($this->subscription->effectiveFrom),
            'effective_until' => $this->subscription->effectiveUntil === null
                ? null : CommercialInstant::encode($this->subscription->effectiveUntil),
            'activation' => $this->activation->value,
            'provider_reference' => $this->provider?->value,
            'commercial_context_reference' => $this->commercialContext,
            'user_capacity_reference' => $this->capacity->user,
            'provider_customer_capacity_reference' => $this->capacity->providerCustomer,
            'reservation_seconds' => $this->reservationSeconds,
            'acceptance_reference' => $this->acceptanceReference,
            'activation_evidence' => $this->activationEvidence,
            'configuration_reference' => $this->configurationReference,
            'configuration_version' => $this->configurationVersion,
            'provider_agreement_reference' => $this->providerAgreementReference,
            'provider_agreement_version' => $this->providerAgreementVersion,
            'regular_offer' => $this->regularOfferSelection?->snapshot(),
        ];
    }
}
