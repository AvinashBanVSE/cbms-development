<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Resolves registered eligible workflow participants for one exact current stage version. */
interface NotificationWorkflowRecipientEligibilityReader
{
    /** @return list<NotificationWorkflowRecipientEligibilityEvidence> */
    public function eligibleParticipants(
        string $participantKind,
        string $workflowReference,
        string $stageReference,
        int $stageVersion,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
    ): array;
}
