<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** One persisted preference fact already resolved for an exact account, purpose and channel. */
final readonly class NotificationPreferenceFact
{
    private const LEVELS = ['global', 'module', 'resource', 'event', 'purpose', 'channel', 'event_channel'];

    public function __construct(
        public string $recipientAccountReference,
        public string $accountContextReference,
        public string $scopeLevel,
        public string $scopeReference,
        public NotificationPreferenceValue $value,
        public string $evidenceReference,
    ) {
        foreach ([$recipientAccountReference, $accountContextReference, $scopeReference, $evidenceReference] as $reference) {
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Notification preference fact is unavailable.');
            }
        }
        if (! in_array($scopeLevel, self::LEVELS, true)) {
            throw new InvalidArgumentException('Notification preference fact is unavailable.');
        }
    }
}
