<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Support\FailClosedSupportParticipantMembershipResolver;
use App\Application\Support\SupportNotificationParticipantMembershipReader;
use InvalidArgumentException;

/** Production composition for delivery-time recipient revalidation from persisted event and policy facts. */
final readonly class DatabaseNotificationRecipientSelectionConsumerResolver implements
    NotificationRecipientSelectionConsumerResolver
{
    private NotificationRecipientSelectionConsumerResolver $consumers;

    public function __construct(?SupportParticipantNotificationMembershipReader $supportMembership = null)
    {
        $membership = $supportMembership
            ?? new SupportNotificationParticipantMembershipReader(new FailClosedSupportParticipantMembershipResolver);
        $this->consumers = new NotificationRecipientSelectionConsumerComposition(
            new DatabaseNotificationEventOccurrenceReader,
            new DatabaseNotificationPolicyEffectiveVersionReader,
            new DatabaseNotificationSpecificUserEligibilityReader,
            new DatabaseNotificationSupportRecordRecipientEligibilityReader($membership),
        );
    }

    public function forConsumer(string $consumerReference): NotificationRecipientSelectionService
    {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $consumerReference) !== 1) {
            throw new InvalidArgumentException('Notification selection consumer is unavailable.');
        }

        return $this->consumers->forConsumer($consumerReference);
    }
}
