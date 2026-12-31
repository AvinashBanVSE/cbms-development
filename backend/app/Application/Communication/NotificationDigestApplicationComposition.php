<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Authorization\AuthorityChangeGuard;

/** Composes digest admission and execution over the same current eligibility guard. */
final readonly class NotificationDigestApplicationComposition
{
    public NotificationDigestLedger $ledger;

    public NotificationDigestExecution $execution;

    public function __construct(NotificationDigestItemEligibilityGuard $itemEligibility)
    {
        $this->ledger = new NotificationDigestLedger($itemEligibility);
        $this->execution = new NotificationDigestExecution(
            new NotificationTimingLedger,
            new NotificationDeliveryLedger,
            $itemEligibility,
        );
    }

    /** Builds the production evidence guard; the registered consumer is explicit and never inferred. */
    public static function database(
        AuthorityChangeGuard $authority,
        NotificationEventOccurrenceReader $occurrences,
        NotificationRecipientSelectionConsumerResolver $consumers,
        string $consumerReference,
    ): self {
        return new self(new DatabaseNotificationDigestItemEligibilityGuard(
            $authority,
            $occurrences,
            $consumers,
            $consumerReference,
        ));
    }
}
