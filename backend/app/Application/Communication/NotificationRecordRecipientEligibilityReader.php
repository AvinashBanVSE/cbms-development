<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Resolves only registered recipient relations for an exact record and context. */
interface NotificationRecordRecipientEligibilityReader
{
    /** @return list<NotificationRecordRecipientEligibilityEvidence> */
    public function eligibleForRecord(
        string $recordReference,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
    ): array;
}
