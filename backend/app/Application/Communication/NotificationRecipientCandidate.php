<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Exact-context recipient identity produced by an authoritative selector; never contains an endpoint. */
final readonly class NotificationRecipientCandidate
{
    public function __construct(
        public string $reference,
        public string $context,
        public string $contextReference,
        public string $eligibilityEvidenceReference,
    ) {
        foreach ([$reference, $contextReference, $eligibilityEvidenceReference] as $value) {
            if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $value) !== 1) {
                throw new InvalidArgumentException('Notification recipient candidate is unavailable.');
            }
        }
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $context) !== 1) {
            throw new InvalidArgumentException('Notification recipient candidate is unavailable.');
        }
    }
}
