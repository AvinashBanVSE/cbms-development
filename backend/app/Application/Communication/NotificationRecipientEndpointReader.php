<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Resolves a current, verified destination without granting consent or delivery authority. */
interface NotificationRecipientEndpointReader
{
    public function verifiedEmailFor(NotificationRecipientCandidate $candidate): ?NotificationRecipientEndpoint;
}
