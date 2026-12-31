<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Non-secret, source-owned evidence references for one admitted digest item. */
final readonly class NotificationDigestItemEligibilityEvidence
{
    public function __construct(
        public string $collectionReference,
        public string $eventOccurrenceReference,
        public string $itemReference,
        public string $actorReference,
        public string $recipientReference,
        public string $contextKind,
        public string $contextReference,
        public string $purpose,
        public string $authorizationEvidenceReference,
        public string $classificationEvidenceReference,
        public string $recipientEligibilityEvidenceReference,
    ) {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $collectionReference) !== 1
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $eventOccurrenceReference) !== 1
            || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $actorReference) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,199}$/D', $itemReference) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $recipientReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $contextKind) !== 1
            || preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $contextReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            throw new InvalidArgumentException('Notification digest item eligibility evidence is unavailable.');
        }
        foreach ([
            $authorizationEvidenceReference,
            $classificationEvidenceReference,
            $recipientEligibilityEvidenceReference,
        ] as $reference) {
            if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Notification digest item eligibility evidence is unavailable.');
            }
        }
    }
}
