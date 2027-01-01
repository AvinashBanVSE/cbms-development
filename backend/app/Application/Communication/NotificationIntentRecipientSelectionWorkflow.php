<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Binds current recipient resolution to the exact claimed durable intent and occurrence. */
final readonly class NotificationIntentRecipientSelectionWorkflow
{
    private NotificationPolicyChannelBindingResolver $channels;

    public function __construct(
        private NotificationRecipientSelectionService $selection,
        ?NotificationPolicyChannelBindingResolver $channels = null,
    ) {
        $this->channels = $channels ?? new DatabaseNotificationPolicyChannelBindingResolver;
    }

    public function resolve(
        CanonicalIdentifier $intent,
        CanonicalIdentifier $worker,
    ): NotificationIntentRecipientSelection {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Notification intent recipient selection requires its owning transaction.');
        }
        SecurityChangeFence::acquire();
        $intentRow = DB::table('communication_notification_intents')->where('id', $intent->value)
            ->lockForUpdate()->first();
        if ($intentRow === null
            || DatabaseRow::string($intentRow, 'state') !== NotificationIntentState::Processing->value
            || DatabaseRow::nullableString($intentRow, 'claimed_by') !== $worker->value
            || ! $this->claimIsCurrent($intentRow)) {
            throw new InvalidArgumentException('Claimed notification intent is unavailable.');
        }

        // Keep the shared intent -> occurrence lock order used by notification claim and recovery paths.
        $occurrenceId = DatabaseRow::string($intentRow, 'occurrence_id');
        $occurrence = DB::table('communication_notification_schedule_occurrences')->where('id', $occurrenceId)
            ->lockForUpdate()->first();
        if ($occurrence === null
            || DatabaseRow::string($occurrence, 'state') !== NotificationScheduleOccurrenceState::Processing->value
            || DatabaseRow::nullableString($occurrence, 'claimed_by') !== $worker->value
            || ! $this->claimIsCurrent($occurrence)
            || DatabaseRow::string($occurrence, 'policy_version_id') !== DatabaseRow::string($intentRow, 'policy_version_id')) {
            throw new InvalidArgumentException('Claimed notification occurrence is unavailable.');
        }

        $policyVersion = CanonicalIdentifier::fromString(DatabaseRow::string($intentRow, 'policy_version_id'));
        $selection = $this->selection->selectForPolicyVersion(
            CanonicalIdentifier::fromString($occurrenceId), $policyVersion,
        );
        $purpose = DatabaseRow::string($intentRow, 'purpose');
        if ($selection->purpose !== $purpose) {
            throw new InvalidArgumentException('Notification intent purpose does not match its effective policy.');
        }
        $channel = $this->channels->current($selection->configuration->channelCatalogue);
        if ($channel->catalogue->value !== $selection->configuration->channelCatalogue->value) {
            throw new InvalidArgumentException('Notification policy channel binding does not match its effective version.');
        }

        return new NotificationIntentRecipientSelection(
            $intent,
            CanonicalIdentifier::fromString($occurrenceId),
            $policyVersion,
            $purpose,
            $selection->configuration->timing,
            $selection,
            $channel,
        );
    }

    private function claimIsCurrent(object $row): bool
    {
        $claimedUntil = DatabaseRow::nullableString($row, 'claimed_until');

        return $claimedUntil !== null && CarbonImmutable::parse($claimedUntil)->greaterThan(CarbonImmutable::now());
    }
}
