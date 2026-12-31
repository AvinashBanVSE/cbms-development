<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Evidence of an eligible current assignee for the exact registered assignment version. */
final readonly class NotificationAssignmentRecipientEligibilityEvidence
{
    public function __construct(
        public NotificationRecipientCandidate $candidate,
        public string $assignmentReference,
        public int $assignmentVersion,
        public string $context,
        public string $contextReference,
        public string $eligibilityEvidenceReference,
    ) {
        foreach ([$assignmentReference, $context, $contextReference, $eligibilityEvidenceReference] as $value) {
            if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
                || preg_match('/[\r\n\x00]/', $value) === 1) {
                throw new InvalidArgumentException('Notification assignment recipient evidence is unavailable.');
            }
        }
        if ($assignmentVersion < 1) {
            throw new InvalidArgumentException('Notification assignment recipient evidence is unavailable.');
        }
    }
}
