<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Materializes a complete claimed intent recipient plan atomically; it never dispatches externally. */
final readonly class NotificationIntentDeliveryPlanExecution
{
    public function __construct(
        private NotificationIntentRecipientSelectionWorkflow $selection,
        private NotificationDeliveryLedger $deliveries,
        private NotificationTimingLedger $timing,
    ) {}

    /** @return list<CanonicalIdentifier> */
    public function execute(
        CanonicalIdentifier $intent,
        CanonicalIdentifier $worker,
        string $reason,
    ): array {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Notification intent delivery planning requires its owning transaction.');
        }
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Notification intent delivery planning reason is invalid.');
        }

        $resolved = $this->selection->resolve($intent, $worker);
        $intentRow = DB::table('communication_notification_intents')->where('id', $intent->value)
            ->lockForUpdate()->first();
        $occurrenceRow = DB::table('communication_notification_schedule_occurrences')
            ->where('id', $resolved->occurrence->value)->lockForUpdate()->first();
        if ($intentRow === null || $occurrenceRow === null
            || DatabaseRow::string($intentRow, 'state') !== NotificationIntentState::Processing->value
            || DatabaseRow::string($intentRow, 'occurrence_id') !== $resolved->occurrence->value
            || DatabaseRow::string($intentRow, 'policy_version_id') !== $resolved->policyVersion->value
            || DatabaseRow::string($intentRow, 'purpose') !== $resolved->purpose
            || DatabaseRow::nullableString($intentRow, 'claimed_by') !== $worker->value
            || DatabaseRow::string($occurrenceRow, 'state') !== NotificationScheduleOccurrenceState::Processing->value
            || DatabaseRow::string($occurrenceRow, 'policy_version_id') !== $resolved->policyVersion->value
            || DatabaseRow::nullableString($occurrenceRow, 'claimed_by') !== $worker->value
            || ! $this->claimIsCurrent($intentRow) || ! $this->claimIsCurrent($occurrenceRow)) {
            throw new InvalidArgumentException('Claimed notification delivery plan is unavailable.');
        }

        $validUntilValue = DatabaseRow::nullableString($occurrenceRow, 'valid_until');
        $validUntil = $validUntilValue === null ? null : CarbonImmutable::parse($validUntilValue);
        if ($validUntil !== null && $validUntil->lessThanOrEqualTo(CarbonImmutable::now())) {
            $this->timing->transitionIntent(
                $intent, DatabaseRow::integer($intentRow, 'revision'), NotificationIntentState::Expired,
                $worker, $reason,
            );
            $this->timing->transitionOccurrence(
                $resolved->occurrence, DatabaseRow::integer($occurrenceRow, 'revision'),
                NotificationScheduleOccurrenceState::Expired, $worker, $reason,
            );

            return [];
        }
        if ($resolved->timing === 'digest') {
            throw new InvalidArgumentException('Digest notification requires collection execution.');
        }
        $deliveryIds = [];
        foreach ($resolved->recipients->recipients as $recipient) {
            $idempotencyKey = 'notification_intent_'.$intent->value.'_recipient_'.hash('sha256', $recipient->reference);
            $existingId = DB::table('communication_notification_deliveries')
                ->where('idempotency_key', $idempotencyKey)->lockForUpdate()->value('id');
            $delivery = is_string($existingId)
                ? CanonicalIdentifier::fromString($existingId)
                : CanonicalIdentifier::generate();
            $this->deliveries->materializePending(
                $delivery,
                $resolved->occurrence,
                $resolved->policyVersion,
                $recipient->reference,
                $resolved->purpose,
                $resolved->channel->channel,
                $idempotencyKey,
                $validUntil,
                $worker,
                $reason,
                $intent,
                $resolved->channel,
                $recipient->eligibilityEvidenceReference,
                $recipient->context,
                $recipient->contextReference,
                $resolved->consumerReference,
            );
            $deliveryIds[] = $delivery;
        }

        $intentRevision = DatabaseRow::integer($intentRow, 'revision');
        $occurrenceRevision = DatabaseRow::integer($occurrenceRow, 'revision');
        if ($deliveryIds === []) {
            $this->timing->transitionIntent(
                $intent, $intentRevision, NotificationIntentState::Suppressed, $worker,
                $reason,
            );
            $this->timing->transitionOccurrence(
                $resolved->occurrence, $occurrenceRevision, NotificationScheduleOccurrenceState::Skipped,
                $worker, $reason,
            );

            return [];
        }

        $this->timing->transitionIntent(
            $intent, $intentRevision, NotificationIntentState::Completed, $worker, $reason,
        );
        $this->timing->transitionOccurrence(
            $resolved->occurrence, $occurrenceRevision, NotificationScheduleOccurrenceState::Completed,
            $worker, $reason,
        );

        return $deliveryIds;
    }

    private function claimIsCurrent(object $row): bool
    {
        $claimedUntil = DatabaseRow::nullableString($row, 'claimed_until');

        return $claimedUntil !== null && CarbonImmutable::parse($claimedUntil)->greaterThan(CarbonImmutable::now());
    }
}
