<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact current subscription state submitted to the owning restriction checks before restoration. */
final readonly class CommercialSubscriptionRestorationBinding
{
    public function __construct(
        public CanonicalIdentifier $subscription,
        public int $expectedRevision,
        public CommercialSubscriptionState $currentState,
        public CommercialSubscriptionState $priorState,
        public CommercialSubscriptionState $targetState,
        public CommercialSubscriptionFamily $family,
        public string $subjectReference,
        public string $commercialAccountReference,
        public string $productReference,
        public int $productVersion,
        public string $acceptedTermsFingerprint,
        public string $effectiveFrom,
        public ?string $effectiveUntil,
        public string $suspensionReason,
        public CanonicalIdentifier $actor,
    ) {
        try {
            $start = CommercialInstant::parse($effectiveFrom);
            $end = $effectiveUntil === null ? null : CommercialInstant::parse($effectiveUntil);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Commercial subscription restoration binding is unavailable.',
                previous: $exception);
        }
        if ($expectedRevision < 1 || $currentState !== CommercialSubscriptionState::Suspended
            || $priorState !== $targetState || $productVersion < 1
            || $subjectReference === '' || $commercialAccountReference === '' || $productReference === ''
            || $suspensionReason === '' || ($end !== null && $end <= $start)
            || preg_match('/^[a-f0-9]{64}$/D', $acceptedTermsFingerprint) !== 1) {
            throw new InvalidArgumentException('Commercial subscription restoration binding is unavailable.');
        }
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        return [
            'subscription_id' => $this->subscription->value,
            'expected_revision' => $this->expectedRevision,
            'current_state' => $this->currentState->value,
            'prior_state' => $this->priorState->value,
            'target_state' => $this->targetState->value,
            'family' => $this->family->value,
            'subject_reference' => $this->subjectReference,
            'commercial_account_reference' => $this->commercialAccountReference,
            'product_reference' => $this->productReference,
            'product_version' => $this->productVersion,
            'accepted_terms_fingerprint' => $this->acceptedTermsFingerprint,
            'effective_from' => $this->effectiveFrom,
            'effective_until' => $this->effectiveUntil,
            'suspension_reason' => $this->suspensionReason,
            'actor_reference' => $this->actor->value,
        ];
    }
}
