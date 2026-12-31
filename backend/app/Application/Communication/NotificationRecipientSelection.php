<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Stable, deduplicated recipient identities and the exact source capability used to resolve them. */
final readonly class NotificationRecipientSelection
{
    /** @param list<NotificationRecipientCandidate> $recipients */
    public function __construct(
        public string $capability,
        public string $purpose,
        public string $context,
        public string $contextReference,
        public array $recipients,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $capability) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $context) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $contextReference) !== 1
            || ! array_is_list($recipients)) {
            throw new InvalidArgumentException('Notification recipient selection is unavailable.');
        }
        $previousReference = null;
        foreach ($recipients as $recipient) {
            if (! $recipient instanceof NotificationRecipientCandidate
                || $recipient->context !== $context
                || $recipient->contextReference !== $contextReference
                || ($previousReference !== null && strcmp($previousReference, $recipient->reference) >= 0)) {
                throw new InvalidArgumentException('Notification recipient selection is unavailable.');
            }
            $previousReference = $recipient->reference;
        }
    }
}
