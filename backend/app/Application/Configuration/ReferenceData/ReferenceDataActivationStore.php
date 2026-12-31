<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Shared\Identity\CanonicalIdentifier;

/** Activates staged, validated source snapshots without editing their immutable evidence. */
interface ReferenceDataActivationStore
{
    public function activate(
        CanonicalIdentifier $batchReference,
        CanonicalIdentifier $actor,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): ReferenceDataActiveSnapshot;

    public function current(string $dataset): ?ReferenceDataActiveSnapshot;
}
