<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Application\Execution\TrustedContext;
use App\Application\Provisioning\CreationPlan;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact in-transaction handoff from initial commercial establishment to creation completion. */
final readonly class CommercialInitialProvisioningReceipt
{
    public function __construct(
        public string $attemptReference,
        public CanonicalIdentifier $subscription,
        public CommercialInitialOfferAcceptanceBinding $acceptanceBinding,
    ) {
        try {
            CanonicalIdentifier::fromString($attemptReference);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Initial commercial completion binding is unavailable.', previous: $exception);
        }
        if ($acceptanceBinding->attemptReference !== $attemptReference
            || $acceptanceBinding->offer->subscription->subjectReference !== $acceptanceBinding->plan->business->value
            || $acceptanceBinding->offer->activation !== CommercialSubscriptionState::Trial
                && $acceptanceBinding->offer->activation !== CommercialSubscriptionState::Active) {
            throw new InvalidArgumentException('Initial commercial completion binding is unavailable.');
        }
    }

    public function matches(TrustedContext $actor, CreationPlan $plan, string $attempt): bool
    {
        return $this->attemptReference === $attempt
            && $this->acceptanceBinding->actor->account->value === $actor->account->value
            && $this->acceptanceBinding->actor->context->value === $actor->context->value
            && hash_equals($this->acceptanceBinding->plan->binding($actor), $plan->binding($actor))
            && $this->acceptanceBinding->offer->subscription->subjectReference === $plan->business->value
            && $this->acceptanceBinding->offer->subscription->family === ($plan->kind->value === 'provider'
                ? CommercialSubscriptionFamily::ServiceProvider : CommercialSubscriptionFamily::Customer);
    }
}
