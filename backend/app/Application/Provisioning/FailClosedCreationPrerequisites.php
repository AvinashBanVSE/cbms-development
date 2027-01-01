<?php

declare(strict_types=1);

namespace App\Application\Provisioning;

use App\Application\Execution\TrustedContext;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Internal creation remains non-serving until every owning prerequisite is qualified and bound. */
final readonly class FailClosedCreationPrerequisites implements CreationPrerequisites
{
    public function assertCurrentCreator(TrustedContext $actor, CreationPlan $plan): void
    {
        throw new InvalidArgumentException('Creation prerequisites are unavailable.');
    }

    public function assertCommercialBeforeAccount(
        TrustedContext $actor,
        CreationPlan $plan,
        CanonicalIdentifier $business,
        string $attempt,
    ): ?CreationCapacity {
        throw new InvalidArgumentException('Creation prerequisites are unavailable.');
    }

    public function assertCompleteAuthorityAndCapacity(
        TrustedContext $actor,
        CreationPlan $plan,
        CanonicalIdentifier $business,
        CanonicalIdentifier $account,
        string $attempt,
        ?CreationCapacity $capacity = null,
    ): void {
        throw new InvalidArgumentException('Creation prerequisites are unavailable.');
    }
}
