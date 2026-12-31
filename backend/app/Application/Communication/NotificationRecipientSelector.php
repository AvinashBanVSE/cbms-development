<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Resolves candidates from authoritative facts for one registered selector family. */
interface NotificationRecipientSelector
{
    public function family(): string;

    /** @return list<NotificationRecipientCandidate> */
    public function resolve(NotificationRecipientSelectionRequest $request): array;
}
