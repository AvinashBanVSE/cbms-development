<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Exact participant evidence bound to one workflow stage and version. */
final readonly class NotificationWorkflowRecipientEligibilityEvidence
{
    public function __construct(
        public NotificationRecipientCandidate $candidate,
        public string $participantKind,
        public string $workflowReference,
        public string $stageReference,
        public int $stageVersion,
        public string $context,
        public string $contextReference,
        public string $eligibilityEvidenceReference,
    ) {
        foreach ([$participantKind, $workflowReference, $stageReference, $context,
            $contextReference, $eligibilityEvidenceReference] as $value) {
            if ($value === '' || trim($value) !== $value || mb_strlen($value) > 150
                || preg_match('/[\r\n\x00]/', $value) === 1) {
                throw new InvalidArgumentException('Notification workflow recipient evidence is unavailable.');
            }
        }
        if ($stageVersion < 1) {
            throw new InvalidArgumentException('Notification workflow recipient evidence is unavailable.');
        }
    }
}
