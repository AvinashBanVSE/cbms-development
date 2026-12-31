<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Verified destination resolved from an authoritative endpoint source. */
final readonly class NotificationRecipientEndpoint
{
    public function __construct(
        public string $recipientReference,
        public string $channel,
        public string $endpointReference,
        public string $destination,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $recipientReference) !== 1
            || $channel !== 'email'
            || preg_match('/^email-endpoint\.[a-f0-9]{64}$/D', $endpointReference) !== 1
            || ! EmailEndpointValidator::accepts($destination)) {
            throw new InvalidArgumentException('Notification recipient endpoint is unavailable.');
        }
    }
}
