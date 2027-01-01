<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Plans independent, version-bound Sub-Portal lifecycle changes. */
final class BusinessLifecycleProviderPolicy
{
    public static function transition(
        BusinessLifecycleEntityVersion $provider,
        BusinessState $next,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
        ?string $approvalReference,
        DateTimeImmutable $effectiveAt,
    ): BusinessLifecycleProviderTransitionPlan {
        if ($provider->kind !== BusinessKind::Provider || ! $provider->state->permits($next) ||
            $provider->lastLifecycleOperationId?->value === $operationId->value ||
            trim($actorReference) === '' || mb_strlen($actorReference) > 150 ||
            trim($reason) === '' || mb_strlen($reason) > 500 ||
            ($approvalReference !== null && (trim($approvalReference) === '' || mb_strlen($approvalReference) > 150))) {
            throw new InvalidArgumentException('Sub-Portal lifecycle transition is unavailable.');
        }

        return new BusinessLifecycleProviderTransitionPlan(
            new BusinessLifecycleTransition(
                $provider->id,
                BusinessKind::Provider,
                $provider->state,
                $next,
                $provider->version,
                $operationId,
            ),
            $provider->lastLifecycleOperationId,
            $actorReference,
            $reason,
            $approvalReference,
            $effectiveAt,
        );
    }
}
