<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Safe result of one bounded security notification projection recovery pass. */
final readonly class SecurityNotificationProjectionBatch
{
    /** @param list<CanonicalIdentifier> $projected @param list<CanonicalIdentifier> $deferred */
    public function __construct(public array $projected, public array $deferred)
    {
        if (! array_is_list($projected) || ! array_is_list($deferred)) {
            throw new InvalidArgumentException('Security notification projection batch is unavailable.');
        }
        foreach ([...$projected, ...$deferred] as $outbox) {
            if (! $outbox instanceof CanonicalIdentifier) {
                throw new InvalidArgumentException('Security notification projection batch is unavailable.');
            }
        }
    }
}
