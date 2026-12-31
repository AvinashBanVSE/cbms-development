<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

/** Safe result of a bounded Support SLA projection reconciliation pass. */
final readonly class SupportSlaNotificationProjectionBatch
{
    /** @param list<CanonicalIdentifier> $projected @param list<CanonicalIdentifier> $deferred */
    public function __construct(public array $projected, public array $deferred)
    {
        if (! array_is_list($projected) || ! array_is_list($deferred)) {
            throw new \InvalidArgumentException('Support SLA notification projection batch is unavailable.');
        }
        foreach ([...$projected, ...$deferred] as $record) {
            if (! $record instanceof CanonicalIdentifier) {
                throw new \InvalidArgumentException('Support SLA notification projection batch is unavailable.');
            }
        }
    }
}
