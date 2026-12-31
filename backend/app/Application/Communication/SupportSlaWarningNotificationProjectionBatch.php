<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

/** Safe result of a bounded warning projection reconciliation pass. */
final readonly class SupportSlaWarningNotificationProjectionBatch
{
    /** @param list<CanonicalIdentifier> $projected @param list<CanonicalIdentifier> $deferred */
    public function __construct(public array $projected, public array $deferred)
    {
        if (! array_is_list($projected) || ! array_is_list($deferred)) {
            throw new \InvalidArgumentException('Support SLA warning projection batch is unavailable.');
        }
        foreach ([...$projected, ...$deferred] as $warning) {
            if (! $warning instanceof CanonicalIdentifier) {
                throw new \InvalidArgumentException('Support SLA warning projection batch is unavailable.');
            }
        }
    }
}
