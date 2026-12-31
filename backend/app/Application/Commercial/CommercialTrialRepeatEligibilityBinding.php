<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact prior-trial history and current terms requiring an authorized repeat decision. */
final readonly class CommercialTrialRepeatEligibilityBinding
{
    /** @param array<array-key,mixed> $priorTrialSubscriptionIds */
    public function __construct(
        public CommercialSubscriptionFamily $family,
        public string $subjectReference,
        public CanonicalIdentifier $currentSubscription,
        public array $priorTrialSubscriptionIds,
        public string $acceptedTermsFingerprint,
        public string $eligibilityReference,
        public string $activationEvidence,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $subjectReference) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $acceptedTermsFingerprint) !== 1
            || ! array_is_list($priorTrialSubscriptionIds) || $priorTrialSubscriptionIds === []) {
            throw new InvalidArgumentException('Commercial Trial repeat eligibility binding is unavailable.');
        }
        foreach ([$eligibilityReference, $activationEvidence] as $reference) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{1,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Commercial Trial repeat eligibility evidence is unavailable.');
            }
        }
        foreach ($priorTrialSubscriptionIds as $subscriptionId) {
            if (! is_string($subscriptionId)) {
                throw new InvalidArgumentException('Commercial Trial repeat eligibility history is unavailable.');
            }
            CanonicalIdentifier::fromString($subscriptionId);
        }
        if (count($priorTrialSubscriptionIds) !== count(array_unique($priorTrialSubscriptionIds))) {
            throw new InvalidArgumentException('Commercial Trial repeat eligibility history is unavailable.');
        }
    }
}
