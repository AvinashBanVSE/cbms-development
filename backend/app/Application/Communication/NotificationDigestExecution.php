<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Finalizes one closed digest plan into durable work; it never dispatches externally. */
final class NotificationDigestExecution
{
    public function __construct(
        private readonly NotificationTimingLedger $timing,
        private readonly NotificationDeliveryLedger $deliveries,
        private readonly NotificationDigestItemEligibilityGuard $itemEligibility = new FailClosedNotificationDigestItemEligibilityGuard,
    ) {}

    public function materializeClosedCollection(
        CanonicalIdentifier $collection,
        CanonicalIdentifier $delivery,
        string $channel,
        NotificationPolicyChannelBinding $channelBinding,
        CarbonImmutable $validUntil,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $this->requireTransaction();
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $channel) !== 1
            || $channelBinding->channel !== $channel
            || $validUntil->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw new InvalidArgumentException('Notification digest delivery boundary is unavailable.');
        }
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Notification digest operation reason is invalid.');
        }
        $collectionRow = DB::table('communication_notification_digest_collections')
            ->where('id', $collection->value)->lockForUpdate()->first();
        if ($collectionRow === null || DatabaseRow::string($collectionRow, 'state') !== NotificationDigestCollectionState::Closed->value
            || DatabaseRow::nullableString($collectionRow, 'source_intent_id') === null) {
            throw new InvalidArgumentException('Closed notification digest collection is unavailable.');
        }
        $collectionSourceIntent = DatabaseRow::string($collectionRow, 'source_intent_id');
        $collectionOccurrence = DatabaseRow::string($collectionRow, 'occurrence_id');
        $collectionPolicyVersion = DatabaseRow::string($collectionRow, 'policy_version_id');
        $collectionRecipient = DatabaseRow::string($collectionRow, 'recipient_reference');
        $recipientEligibilityEvidenceReference = DatabaseRow::nullableString(
            $collectionRow, 'recipient_eligibility_evidence_reference',
        );
        $recipientContextKind = DatabaseRow::nullableString($collectionRow, 'recipient_context_kind');
        $recipientContextReference = DatabaseRow::nullableString($collectionRow, 'recipient_context_reference');
        $intentRow = DB::table('communication_notification_intents')->where('id', $collectionSourceIntent)
            ->lockForUpdate()->first();
        if ($intentRow === null || DatabaseRow::string($intentRow, 'occurrence_id') !== $collectionOccurrence
            || DatabaseRow::string($intentRow, 'policy_version_id') !== $collectionPolicyVersion) {
            throw new InvalidArgumentException('Notification digest intent binding is unavailable.');
        }
        $deliveryKey = 'digest_collection_'.$collection->value;
        $intentId = DatabaseRow::string($intentRow, 'id');
        $intentState = DatabaseRow::string($intentRow, 'state');
        $intentPurpose = DatabaseRow::string($intentRow, 'purpose');
        if ($intentState === NotificationIntentState::Completed->value) {
            $existing = DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->where('idempotency_key', $deliveryKey)->where('source_intent_id', $intentId)->first();
            if ($existing !== null
                && DatabaseRow::string($existing, 'source_occurrence_id') === $collectionOccurrence
                && DatabaseRow::string($existing, 'policy_version_id') === $collectionPolicyVersion
                && DatabaseRow::string($existing, 'recipient_reference') === $collectionRecipient
                && DatabaseRow::nullableString($existing, 'recipient_eligibility_evidence_reference') === $recipientEligibilityEvidenceReference
                && DatabaseRow::nullableString($existing, 'recipient_context_kind') === $recipientContextKind
                && DatabaseRow::nullableString($existing, 'recipient_context_reference') === $recipientContextReference
                && DatabaseRow::string($existing, 'purpose') === $intentPurpose
                && DatabaseRow::string($existing, 'channel') === $channel
                && DatabaseRow::nullableString($existing, 'channel_catalogue_id') === $channelBinding->catalogue->value
                && DatabaseRow::nullableString($existing, 'channel_contract_version_id') === $channelBinding->contractVersion->value
                && DatabaseRow::nullableInteger($existing, 'channel_contract_revision') === $channelBinding->contractRevision
                && DatabaseRow::nullableInteger($existing, 'channel_contract_generation') === $channelBinding->generation
                && DatabaseRow::nullableString($existing, 'valid_until') !== null
                && DatabaseRow::sameTimestamp(DatabaseRow::string($existing, 'valid_until'), $validUntil)) {
                $this->revalidateItems(
                    $collection,
                    $actor,
                    $collectionRecipient,
                    $recipientContextKind,
                    $recipientContextReference,
                    $intentPurpose,
                    $reason,
                    $recipientEligibilityEvidenceReference,
                );

                return;
            }
            throw new InvalidArgumentException('Completed notification digest intent has inconsistent delivery work.');
        }
        $occurrenceRow = DB::table('communication_notification_schedule_occurrences')
            ->where('id', $collectionRow->occurrence_id)->lockForUpdate()->first();
        if ($intentState === NotificationIntentState::Suppressed->value
            && $occurrenceRow !== null
            && DatabaseRow::string($occurrenceRow, 'state') === NotificationScheduleOccurrenceState::Skipped->value
            && ! DB::table('communication_notification_digest_items')->where('collection_id', $collection->value)->exists()
            && ! DB::table('communication_notification_deliveries')->where('idempotency_key', $deliveryKey)->exists()) {
            return;
        }
        if ($intentState !== NotificationIntentState::Processing->value) {
            throw new InvalidArgumentException('Processing notification digest intent is unavailable.');
        }
        if ($occurrenceRow === null || DatabaseRow::string($occurrenceRow, 'state') !== NotificationScheduleOccurrenceState::Processing->value) {
            throw new InvalidArgumentException('Processing notification occurrence is unavailable for digest completion.');
        }
        if (! DB::table('communication_notification_digest_items')->where('collection_id', $collection->value)->exists()) {
            $this->timing->transitionIntent(
                CanonicalIdentifier::fromString($intentId), DatabaseRow::integer($intentRow, 'revision'),
                NotificationIntentState::Suppressed, $actor, $reason,
            );
            $this->timing->transitionOccurrence(
                CanonicalIdentifier::fromString(DatabaseRow::string($occurrenceRow, 'id')),
                DatabaseRow::integer($occurrenceRow, 'revision'),
                NotificationScheduleOccurrenceState::Skipped, $actor, $reason,
            );

            return;
        }
        if ($recipientEligibilityEvidenceReference === null || $recipientContextKind === null || $recipientContextReference === null) {
            throw new InvalidArgumentException('Notification digest recipient eligibility binding is unavailable.');
        }
        $this->revalidateItems(
            $collection,
            $actor,
            $collectionRecipient,
            $recipientContextKind,
            $recipientContextReference,
            $intentPurpose,
            $reason,
            $recipientEligibilityEvidenceReference,
        );

        $this->deliveries->materializePending(
            $delivery,
            CanonicalIdentifier::fromString($collectionOccurrence),
            CanonicalIdentifier::fromString($collectionPolicyVersion),
            $collectionRecipient,
            $intentPurpose,
            $channel,
            $deliveryKey,
            $validUntil,
            $actor,
            $reason,
            CanonicalIdentifier::fromString($intentId),
            $channelBinding,
            $recipientEligibilityEvidenceReference,
            $recipientContextKind,
            $recipientContextReference,
        );
        $this->timing->transitionIntent(
            CanonicalIdentifier::fromString($intentId), DatabaseRow::integer($intentRow, 'revision'),
            NotificationIntentState::Completed, $actor, $reason,
        );
        $this->timing->transitionOccurrence(
            CanonicalIdentifier::fromString(DatabaseRow::string($occurrenceRow, 'id')), DatabaseRow::integer($occurrenceRow, 'revision'),
            NotificationScheduleOccurrenceState::Completed, $actor, $reason,
        );
    }

    private function revalidateItems(
        CanonicalIdentifier $collection,
        CanonicalIdentifier $actor,
        string $recipientReference,
        ?string $contextKind,
        ?string $contextReference,
        string $purpose,
        string $reason,
        ?string $recipientEligibilityEvidenceReference,
    ): void {
        if ($recipientEligibilityEvidenceReference === null || $contextKind === null || $contextReference === null) {
            throw new InvalidArgumentException('Notification digest recipient eligibility binding is unavailable.');
        }
        $items = DB::table('communication_notification_digest_items')->where('collection_id', $collection->value)
            ->orderBy('event_occurrence_id')->lockForUpdate()->get([
                'event_occurrence_id', 'item_reference', 'classification_evidence_reference',
                'recipient_eligibility_evidence_reference',
            ]);
        foreach ($items as $item) {
            $currentEvidence = $this->itemEligibility->revalidate(new NotificationDigestItemEligibilityRequest(
                $collection,
                CanonicalIdentifier::fromString(DatabaseRow::string($item, 'event_occurrence_id')),
                DatabaseRow::string($item, 'item_reference'),
                $actor,
                $recipientReference,
                $contextKind,
                $contextReference,
                $purpose,
                $reason,
            ));
            if ($currentEvidence->collectionReference !== $collection->value
                || $currentEvidence->eventOccurrenceReference !== DatabaseRow::string($item, 'event_occurrence_id')
                || $currentEvidence->itemReference !== DatabaseRow::string($item, 'item_reference')
                || $currentEvidence->recipientReference !== $recipientReference
                || $currentEvidence->contextKind !== $contextKind
                || $currentEvidence->contextReference !== $contextReference
                || $currentEvidence->purpose !== $purpose
                || $currentEvidence->classificationEvidenceReference
                    !== DatabaseRow::string($item, 'classification_evidence_reference')
                || $currentEvidence->recipientEligibilityEvidenceReference
                    !== DatabaseRow::string($item, 'recipient_eligibility_evidence_reference')) {
                throw new InvalidArgumentException('Notification digest item disclosure evidence is stale.');
            }
        }
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Notification digest execution requires its owning transaction.');
        }
    }
}
