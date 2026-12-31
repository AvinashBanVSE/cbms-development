<?php

declare(strict_types=1);

namespace App\Application\Communication;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Trusted, versioned fixed-interval retry bounds for one delivery. */
final readonly class NotificationDeliveryRetryPolicy
{
    public function __construct(
        public int $maximumRetries = 0,
        public ?int $retryIntervalSeconds = null,
        public ?int $maximumRetryAgeSeconds = null,
    ) {
        if ($maximumRetries < 0
            || ($maximumRetries === 0 && ($retryIntervalSeconds !== null || $maximumRetryAgeSeconds !== null))
            || ($maximumRetries > 0 && ($retryIntervalSeconds === null || $retryIntervalSeconds < 1
                || $maximumRetryAgeSeconds === null || $maximumRetryAgeSeconds <= $retryIntervalSeconds))) {
            throw new InvalidArgumentException('Notification delivery retry policy is unavailable.');
        }
    }

    public function allowsRetryAfterAttempt(int $attemptSequence): bool
    {
        return $attemptSequence > 0 && $attemptSequence <= $this->maximumRetries;
    }

    /** Return the persisted retry instant only while both the policy age and delivery validity permit it. */
    public function nextRetryAt(
        int $attemptSequence,
        CarbonImmutable $deliveryCreatedAt,
        CarbonImmutable $now,
        ?CarbonImmutable $validUntil,
    ): ?CarbonImmutable {
        if (! $this->allowsRetryAfterAttempt($attemptSequence)
            || $this->retryIntervalSeconds === null || $this->maximumRetryAgeSeconds === null) {
            return null;
        }

        $retryAt = $now->utc()->addSeconds($this->retryIntervalSeconds);
        $deadline = $deliveryCreatedAt->utc()->addSeconds($this->maximumRetryAgeSeconds);
        if ($validUntil !== null && $validUntil->utc()->lessThan($deadline)) {
            $deadline = $validUntil->utc();
        }

        return $retryAt->lessThan($deadline) ? $retryAt : null;
    }
}
