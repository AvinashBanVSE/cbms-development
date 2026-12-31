<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Stable, deduplicated recipient identities and the exact source capability used to resolve them. */
final readonly class NotificationRecipientSelection
{
    public string $capability;

    public string $context;

    /** @param list<NotificationRecipientCandidate> $recipients */
    public function __construct(
        NotificationRecipientCapabilityContract $capability,
        public string $purpose,
        public string $contextReference,
        public array $recipients,
        public ?string $consumerReference = null,
    ) {
        if ($capability->purpose !== $purpose
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $contextReference) !== 1
            || ! array_is_list($recipients)
            || ($consumerReference !== null && preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $consumerReference) !== 1)) {
            throw new InvalidArgumentException('Notification recipient selection is unavailable.');
        }
        $this->capability = $capability->code;
        $this->context = $capability->context;
        $previousReference = null;
        foreach ($recipients as $recipient) {
            if (! $recipient instanceof NotificationRecipientCandidate
                || $recipient->context !== $this->context
                || $recipient->contextReference !== $contextReference
                || ($previousReference !== null && strcmp($previousReference, $recipient->reference) >= 0)) {
                throw new InvalidArgumentException('Notification recipient selection is unavailable.');
            }
            $previousReference = $recipient->reference;
        }
    }
}
