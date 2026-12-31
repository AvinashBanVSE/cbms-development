<?php

declare(strict_types=1);

namespace App\Application\Commercial;

use App\Shared\Identity\CanonicalIdentifier;

/** Binds a new immutable subscription term to the prior logical subscription. */
final readonly class CommercialSubscriptionRenewalDefinition
{
    /** @param list<CommercialCapacityVersionBinding>|null $capacityBindings */
    public function __construct(
        public CanonicalIdentifier $currentSubscription,
        public CommercialSubscriptionDefinition $replacement,
        public ?array $capacityBindings = null,
    ) {}
}
