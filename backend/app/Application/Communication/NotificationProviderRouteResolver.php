<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

/** Selects one already-qualified provider route for an exact notification channel, purpose and context. */
interface NotificationProviderRouteResolver
{
    public function resolve(
        ProviderChannel $channel,
        string $purpose,
        string $contextKind,
        CanonicalIdentifier $contextId,
    ): ProviderRouteSelectionCandidate;
}
