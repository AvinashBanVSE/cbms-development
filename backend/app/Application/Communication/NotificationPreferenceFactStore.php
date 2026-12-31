<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

/** Durable exact-account preference history with current-scope projection. */
interface NotificationPreferenceFactStore
{
    public function append(
        NotificationPreferenceFact $fact,
        CanonicalIdentifier $actor,
        string $reason,
    ): int;

    /** @return list<NotificationPreferenceFact> One latest fact per exact registered scope. */
    public function currentForAccountContext(string $recipientAccountReference, string $accountContextReference): array;
}
