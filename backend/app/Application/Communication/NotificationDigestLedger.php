<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists bounded digest membership; it does not render, dispatch or mutate source records. */
final class NotificationDigestLedger
{
    public function __construct(
        private readonly NotificationDigestItemEligibilityGuard $itemEligibility = new FailClosedNotificationDigestItemEligibilityGuard,
    ) {}

    public function openCollection(
        CanonicalIdentifier $collection,
        CanonicalIdentifier $occurrence,
        CanonicalIdentifier $intent,
        CanonicalIdentifier $policyVersion,
        string $recipientReference,
        CarbonImmutable $windowStart,
        CarbonImmutable $windowEnd,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
        ?string $recipientEligibilityEvidenceReference = null,
        ?string $recipientContextKind = null,
        ?string $recipientContextReference = null,
    ): void {
        $this->requireTransaction();
        $this->requireReference($recipientReference, 150, 'Notification digest recipient is unavailable.');
        $this->requireIdempotencyKey($idempotencyKey);
        $this->requireReason($reason);
        if (($recipientEligibilityEvidenceReference !== null
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $recipientEligibilityEvidenceReference) !== 1)
            || (($recipientContextKind === null) !== ($recipientContextReference === null))
            || ($recipientContextKind !== null && preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $recipientContextKind) !== 1)
            || ($recipientContextReference !== null
                && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $recipientContextReference) !== 1)) {
            throw new InvalidArgumentException('Notification digest recipient eligibility binding is unavailable.');
        }
        if ($windowEnd->lessThanOrEqualTo($windowStart)) {
            throw new InvalidArgumentException('Notification digest window is unavailable.');
        }
        $existing = DB::table('communication_notification_digest_collections')
            ->where('idempotency_key', $idempotencyKey)->lockForUpdate()->first();
        if ($existing !== null) {
            if (DatabaseRow::string($existing, 'id') !== $collection->value || DatabaseRow::string($existing, 'occurrence_id') !== $occurrence->value
                || DatabaseRow::string($existing, 'source_intent_id') !== $intent->value
                || DatabaseRow::string($existing, 'policy_version_id') !== $policyVersion->value
                || DatabaseRow::string($existing, 'recipient_reference') !== $recipientReference
                || DatabaseRow::nullableString($existing, 'recipient_eligibility_evidence_reference') !== $recipientEligibilityEvidenceReference
                || DatabaseRow::nullableString($existing, 'recipient_context_kind') !== $recipientContextKind
                || DatabaseRow::nullableString($existing, 'recipient_context_reference') !== $recipientContextReference
                || ! DatabaseRow::sameTimestamp(DatabaseRow::string($existing, 'window_start'), $windowStart)
                || ! DatabaseRow::sameTimestamp(DatabaseRow::string($existing, 'window_end'), $windowEnd)) {
                throw new InvalidArgumentException('Notification digest idempotency binding conflicts.');
            }

            return;
        }
        $this->validateIntentBinding($intent, $occurrence, $policyVersion);
        if (DB::table('communication_notification_digest_collections')->where('id', $collection->value)->exists()) {
            throw new InvalidArgumentException('Notification digest collection identity already exists.');
        }
        $now = now();
        DB::table('communication_notification_digest_collections')->insert([
            'id' => $collection->value, 'occurrence_id' => $occurrence->value,
            'source_intent_id' => $intent->value,
            'policy_version_id' => $policyVersion->value, 'recipient_reference' => $recipientReference,
            'recipient_eligibility_evidence_reference' => $recipientEligibilityEvidenceReference,
            'recipient_context_kind' => $recipientContextKind,
            'recipient_context_reference' => $recipientContextReference,
            'window_start' => $windowStart, 'window_end' => $windowEnd,
            'idempotency_key' => $idempotencyKey, 'state' => NotificationDigestCollectionState::Open->value,
            'revision' => 1, 'actor_reference' => $actor->value, 'reason' => $reason,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->history($collection->value, 1, null, NotificationDigestCollectionState::Open->value,
            $actor, $reason, ['id' => $collection->value, 'occurrence_id' => $occurrence->value,
                'source_intent_id' => $intent->value,
                'policy_version_id' => $policyVersion->value, 'recipient_reference' => $recipientReference,
                'recipient_eligibility_evidence_reference' => $recipientEligibilityEvidenceReference,
                'recipient_context_kind' => $recipientContextKind,
                'recipient_context_reference' => $recipientContextReference,
                'window_start' => $windowStart->toIso8601String(), 'window_end' => $windowEnd->toIso8601String(),
                'state' => NotificationDigestCollectionState::Open->value, 'revision' => 1]);
    }

    public function addItem(
        CanonicalIdentifier $collection,
        CanonicalIdentifier $eventOccurrence,
        string $itemReference,
        string $membershipKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $this->requireTransaction();
        $this->requireReference($itemReference, 200, 'Notification digest item reference is unavailable.');
        $this->requireIdempotencyKey($membershipKey);
        $this->requireReason($reason);
        $row = DB::table('communication_notification_digest_collections')->where('id', $collection->value)
            ->lockForUpdate()->first();
        if ($row === null || DatabaseRow::string($row, 'state') !== NotificationDigestCollectionState::Open->value) {
            throw new InvalidArgumentException('Open notification digest collection is unavailable.');
        }
        $sourceIntent = DB::table('communication_notification_intents')
            ->where('id', DatabaseRow::string($row, 'source_intent_id'))->sharedLock()->first(['purpose']);
        if ($sourceIntent === null) {
            throw new InvalidArgumentException('Notification digest source intent is unavailable.');
        }
        $event = DB::table('communication_event_occurrences')->where('id', $eventOccurrence->value)
            ->sharedLock()->first(['occurred_at', 'purpose']);
        if ($event === null) {
            throw new InvalidArgumentException('Notification digest event occurrence is unavailable.');
        }
        if (DatabaseRow::string($event, 'purpose') !== DatabaseRow::string($sourceIntent, 'purpose')) {
            throw new InvalidArgumentException('Notification digest event purpose does not match its collection.');
        }
        try {
            $occurredAt = CarbonImmutable::parse(DatabaseRow::string($event, 'occurred_at'))->utc();
            $windowStart = CarbonImmutable::parse(DatabaseRow::string($row, 'window_start'))->utc();
            $windowEnd = CarbonImmutable::parse(DatabaseRow::string($row, 'window_end'))->utc();
        } catch (\Throwable $exception) {
            throw new InvalidArgumentException('Notification digest collection window is unavailable.', previous: $exception);
        }
        if ($occurredAt->lessThan($windowStart) || $occurredAt->greaterThanOrEqualTo($windowEnd)) {
            throw new InvalidArgumentException('Notification digest event is outside its collection window.');
        }
        $recipientContextKind = DatabaseRow::nullableString($row, 'recipient_context_kind');
        $recipientContextReference = DatabaseRow::nullableString($row, 'recipient_context_reference');
        if ($recipientContextKind === null || $recipientContextReference === null) {
            throw new InvalidArgumentException('Notification digest recipient eligibility binding is unavailable.');
        }
        $eligibilityRequest = new NotificationDigestItemEligibilityRequest(
            $collection,
            $eventOccurrence,
            $itemReference,
            $actor,
            DatabaseRow::string($row, 'recipient_reference'),
            $recipientContextKind,
            $recipientContextReference,
            DatabaseRow::string($sourceIntent, 'purpose'),
            $reason,
        );
        $eligibilityEvidence = $this->itemEligibility->admit($eligibilityRequest);
        if ($eligibilityEvidence->collectionReference !== $collection->value
            || $eligibilityEvidence->eventOccurrenceReference !== $eventOccurrence->value
            || $eligibilityEvidence->itemReference !== $itemReference
            || $eligibilityEvidence->actorReference !== $actor->value
            || $eligibilityEvidence->recipientReference !== $eligibilityRequest->recipientReference
            || $eligibilityEvidence->contextKind !== $recipientContextKind
            || $eligibilityEvidence->contextReference !== $recipientContextReference
            || $eligibilityEvidence->purpose !== $eligibilityRequest->purpose) {
            throw new InvalidArgumentException('Notification digest item eligibility evidence binding is unavailable.');
        }
        $existing = DB::table('communication_notification_digest_items')
            ->where('collection_id', $collection->value)->where('membership_key', $membershipKey)
            ->lockForUpdate()->first();
        if ($existing !== null) {
            if (DatabaseRow::string($existing, 'event_occurrence_id') !== $eventOccurrence->value
                || DatabaseRow::string($existing, 'item_reference') !== $itemReference
                || DatabaseRow::nullableString($existing, 'authorization_evidence_reference') !== $eligibilityEvidence->authorizationEvidenceReference
                || DatabaseRow::nullableString($existing, 'classification_evidence_reference') !== $eligibilityEvidence->classificationEvidenceReference
                || DatabaseRow::nullableString($existing, 'recipient_eligibility_evidence_reference') !== $eligibilityEvidence->recipientEligibilityEvidenceReference) {
                throw new InvalidArgumentException('Notification digest membership conflicts.');
            }

            return;
        }
        if (DB::table('communication_notification_digest_items')
            ->where('collection_id', $collection->value)
            ->where('event_occurrence_id', $eventOccurrence->value)
            ->exists()) {
            throw new InvalidArgumentException('Notification digest event is already a member.');
        }
        DB::table('communication_notification_digest_items')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'collection_id' => $collection->value,
            'event_occurrence_id' => $eventOccurrence->value, 'item_reference' => $itemReference,
            'authorization_evidence_reference' => $eligibilityEvidence->authorizationEvidenceReference,
            'classification_evidence_reference' => $eligibilityEvidence->classificationEvidenceReference,
            'recipient_eligibility_evidence_reference' => $eligibilityEvidence->recipientEligibilityEvidenceReference,
            'membership_key' => $membershipKey, 'actor_reference' => $actor->value,
            'reason' => $reason, 'added_at' => now(),
        ]);
    }

    public function closeCollection(
        CanonicalIdentifier $collection,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return $this->transition($collection, $expectedRevision, NotificationDigestCollectionState::Closed,
            $actor, $reason);
    }

    public function cancelCollection(
        CanonicalIdentifier $collection,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return $this->transition($collection, $expectedRevision, NotificationDigestCollectionState::Cancelled,
            $actor, $reason);
    }

    private function transition(
        CanonicalIdentifier $collection,
        int $expectedRevision,
        NotificationDigestCollectionState $next,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $this->requireTransaction();
        $this->requireReason($reason);
        $row = DB::table('communication_notification_digest_collections')->where('id', $collection->value)
            ->lockForUpdate()->first();
        if ($row === null || DatabaseRow::integer($row, 'revision') !== $expectedRevision) {
            throw new InvalidArgumentException('Notification digest collection is unavailable or stale.');
        }
        $rowId = DatabaseRow::string($row, 'id');
        $rowOccurrence = DatabaseRow::string($row, 'occurrence_id');
        $rowIntent = DatabaseRow::string($row, 'source_intent_id');
        $rowPolicyVersion = DatabaseRow::string($row, 'policy_version_id');
        $rowRecipient = DatabaseRow::string($row, 'recipient_reference');
        $rowEligibilityEvidence = DatabaseRow::nullableString($row, 'recipient_eligibility_evidence_reference');
        $rowRecipientContext = DatabaseRow::nullableString($row, 'recipient_context_kind');
        $rowRecipientContextReference = DatabaseRow::nullableString($row, 'recipient_context_reference');
        $rowWindowStart = DatabaseRow::string($row, 'window_start');
        $rowWindowEnd = DatabaseRow::string($row, 'window_end');
        $current = NotificationDigestCollectionState::from(DatabaseRow::string($row, 'state'));
        if (! $current->allowsTransitionTo($next)) {
            throw new InvalidArgumentException('Notification digest collection transition is unavailable.');
        }
        $revision = $expectedRevision + 1;
        $this->history($rowId, $revision, $current->value, $next->value, $actor, $reason,
            ['id' => $rowId, 'occurrence_id' => $rowOccurrence,
                'source_intent_id' => $rowIntent,
                'policy_version_id' => $rowPolicyVersion, 'recipient_reference' => $rowRecipient,
                'recipient_eligibility_evidence_reference' => $rowEligibilityEvidence,
                'recipient_context_kind' => $rowRecipientContext,
                'recipient_context_reference' => $rowRecipientContextReference,
                'window_start' => $rowWindowStart, 'window_end' => $rowWindowEnd,
                'state' => $next->value, 'revision' => $revision]);
        DB::table('communication_notification_digest_collections')->where('id', $rowId)->update([
            'state' => $next->value, 'revision' => $revision, 'actor_reference' => $actor->value,
            'reason' => $reason, 'updated_at' => now(),
        ]);

        return $revision;
    }

    private function validateIntentBinding(CanonicalIdentifier $intent, CanonicalIdentifier $occurrence,
        CanonicalIdentifier $policyVersion): void
    {
        $row = DB::table('communication_notification_intents')->where('id', $intent->value)
            ->lockForUpdate()->first();
        if ($row === null || DatabaseRow::string($row, 'state') !== NotificationIntentState::Processing->value
            || DatabaseRow::string($row, 'occurrence_id') !== $occurrence->value || DatabaseRow::string($row, 'policy_version_id') !== $policyVersion->value) {
            throw new InvalidArgumentException('Processing notification intent binding is unavailable for digest collection.');
        }
    }

    /** @param array<string,mixed> $snapshot */
    private function history(string $id, int $revision, ?string $from, string $to,
        CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        DB::table('communication_notification_digest_collection_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'collection_id' => $id,
            'revision' => $revision, 'from_state' => $from, 'to_state' => $to,
            'actor_reference' => $actor->value, 'reason' => $reason,
            'snapshot' => $this->json($snapshot), 'recorded_at' => now(),
        ]);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Notification digest work requires its owning transaction.');
        }
    }

    private function requireReference(string $value, int $max, string $message): void
    {
        if ($value === '' || trim($value) !== $value || mb_strlen($value) > $max || preg_match('/[\r\n\x00]/', $value)) {
            throw new InvalidArgumentException($message);
        }
    }

    private function requireIdempotencyKey(string $value): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,199}$/D', $value) !== 1) {
            throw new InvalidArgumentException('Notification digest membership key is unavailable.');
        }
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Notification digest operation reason is invalid.');
        }
    }

    /** @param array<string,mixed> $value */
    private function json(array $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Notification digest history is unavailable.', previous: $exception);
        }
    }
}
