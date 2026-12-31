<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Trusted effective retry limit for one delivery; zero preserves the disabled default. */
final readonly class NotificationDeliveryRetryPolicy
{
    public function __construct(public int $maximumRetries = 0)
    {
        if ($maximumRetries < 0) {
            throw new InvalidArgumentException('Notification delivery retry policy is unavailable.');
        }
    }

    public function allowsRetryAfterAttempt(int $attemptSequence): bool
    {
        return $attemptSequence > 0 && $attemptSequence <= $this->maximumRetries;
    }
}
