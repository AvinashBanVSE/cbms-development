<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Identity\CanonicalIdentifier;

/** Authoritative Group 13/Support bridge for legal restrictions that prohibit resolution closure. */
interface SupportResolutionLegalRestrictionReader
{
    /** Returns only after the current ticket is proven to have no active legal restriction. */
    public function assertNoActiveRestriction(CanonicalIdentifier $ticket): void;
}
