<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Exact immutable membership facts that the current disclosure authority must admit. */
final readonly class NotificationDigestItemEligibilityRequest
{
    public function __construct(
        public CanonicalIdentifier $collection,
        public CanonicalIdentifier $eventOccurrence,
        public string $itemReference,
        public CanonicalIdentifier $actor,
        public string $recipientReference,
        public string $contextKind,
        public string $contextReference,
        public string $purpose,
        public string $reason,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,199}$/D', $itemReference) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $recipientReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $contextKind) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $contextReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Notification digest item eligibility request is unavailable.');
        }
    }
}
