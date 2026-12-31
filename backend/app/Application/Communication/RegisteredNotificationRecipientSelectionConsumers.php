<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Immutable composition of event-specific recipient selectors for delivery-time revalidation. */
final readonly class RegisteredNotificationRecipientSelectionConsumers implements NotificationRecipientSelectionConsumerResolver
{
    /** @param array<string,NotificationRecipientSelectionService> $services */
    public function __construct(private array $services)
    {
        if ($services === []) {
            throw new InvalidArgumentException('Notification selection consumers are unavailable.');
        }
        foreach ($services as $reference => $service) {
            if (! is_string($reference) || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $reference) !== 1
                || ! $service instanceof NotificationRecipientSelectionService
                || $service->consumerReference() !== $reference) {
                throw new InvalidArgumentException('Notification selection consumer registration is unavailable.');
            }
        }
    }

    public function forConsumer(string $consumerReference): NotificationRecipientSelectionService
    {
        return $this->services[$consumerReference]
            ?? throw new InvalidArgumentException('Notification selection consumer is unavailable.');
    }
}
