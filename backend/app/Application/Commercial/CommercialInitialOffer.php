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
}
