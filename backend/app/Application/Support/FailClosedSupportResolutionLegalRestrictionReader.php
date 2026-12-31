<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Automatic closure remains denied until authoritative legal restriction integration is available. */
final class FailClosedSupportResolutionLegalRestrictionReader implements SupportResolutionLegalRestrictionReader
{
    public function assertNoActiveRestriction(CanonicalIdentifier $ticket): void
    {
        throw new InvalidArgumentException('Support legal restriction authority is unavailable.');
    }
}
