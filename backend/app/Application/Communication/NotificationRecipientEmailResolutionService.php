<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Resolves every selected candidate atomically; a missing verified endpoint rejects the whole email plan. */
final readonly class NotificationRecipientEmailResolutionService
{
    public function __construct(private NotificationRecipientEndpointReader $endpoints) {}

    /** @return list<NotificationRecipientEndpoint> */
    public function resolve(NotificationRecipientSelection $selection): array
    {
        $resolved = [];
        foreach ($selection->recipients as $candidate) {
            $endpoint = $this->endpoints->verifiedEmailFor($candidate);
            if ($endpoint === null || $endpoint->recipientReference !== $candidate->reference) {
                throw new InvalidArgumentException('Notification email recipient endpoint is unavailable.');
            }
            $resolved[] = $endpoint;
        }

        return $resolved;
    }
}
