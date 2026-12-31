<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Exact record-to-recipient relation evidence returned by a registered owning record reader. */
final readonly class NotificationRecordRecipientEligibilityEvidence
{
    public function __construct(
        public NotificationRecipientCandidate $candidate,
        public string $recordReference,
        public string $context,
        public string $contextReference,
        public string $recordBindingEvidenceReference,
    ) {
        foreach ([$recordReference, $context, $contextReference, $recordBindingEvidenceReference] as $reference) {
            if ($reference === '' || trim($reference) !== $reference || mb_strlen($reference) > 150
                || preg_match('/[\r\n\x00]/', $reference) === 1) {
                throw new InvalidArgumentException('Notification record recipient evidence is unavailable.');
            }
        }
    }
}
