<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Database\DatabaseRow;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Admits digest membership only for an exact event, current recipient selection and authorized actor. */
final readonly class DatabaseNotificationDigestItemEligibilityGuard implements NotificationDigestItemEligibilityGuard
{
    public function __construct(
        private AuthorityChangeGuard $authority,
        private NotificationEventOccurrenceReader $occurrences,
        private NotificationRecipientSelectionConsumerResolver $consumers,
        private string $consumerReference,
    ) {
        if (preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $consumerReference) !== 1) {
            throw new InvalidArgumentException('Notification digest consumer is unavailable.');
        }
    }

    public function admit(NotificationDigestItemEligibilityRequest $request): NotificationDigestItemEligibilityEvidence
    {
        return $this->evaluate($request, NotificationDigestCollectionState::Open, 'notification_digest_items.admit');
    }

    public function revalidate(NotificationDigestItemEligibilityRequest $request): NotificationDigestItemEligibilityEvidence
    {
        return $this->evaluate($request, NotificationDigestCollectionState::Closed, 'notification_digest_items.disclose');
    }

    private function evaluate(
        NotificationDigestItemEligibilityRequest $request,
        NotificationDigestCollectionState $requiredState,
        string $operation,
    ): NotificationDigestItemEligibilityEvidence {
        if (DB::transactionLevel() < 1 || $request->reason === '' || trim($request->reason) !== $request->reason
            || mb_strlen($request->reason) > 500 || preg_match('/[\r\n\x00]/', $request->reason) === 1) {
            throw new InvalidArgumentException('Notification digest item admission is unavailable.');
        }
        SecurityChangeFence::acquire();
        $collection = DB::table('communication_notification_digest_collections')
            ->where('id', $request->collection->value)->lockForUpdate()->first([
                'source_intent_id', 'policy_version_id', 'recipient_reference',
                'recipient_eligibility_evidence_reference', 'recipient_context_kind', 'recipient_context_reference',
                'state', 'revision',
            ]);
        if ($collection === null || DatabaseRow::string($collection, 'state') !== $requiredState->value
            || DatabaseRow::value($collection, 'recipient_eligibility_evidence_reference') === null
            || DatabaseRow::string($collection, 'recipient_reference') !== $request->recipientReference
            || DatabaseRow::string($collection, 'recipient_context_kind') !== $request->contextKind
            || DatabaseRow::string($collection, 'recipient_context_reference') !== $request->contextReference) {
            throw new InvalidArgumentException('Notification digest item admission binding is unavailable.');
        }
        $intent = DB::table('communication_notification_intents')
            ->where('id', DatabaseRow::string($collection, 'source_intent_id'))
            ->sharedLock()->first(['purpose', 'policy_version_id']);
        if ($intent === null || DatabaseRow::string($intent, 'purpose') !== $request->purpose
            || DatabaseRow::string($intent, 'policy_version_id') !== DatabaseRow::string($collection, 'policy_version_id')) {
            throw new InvalidArgumentException('Notification digest item source intent is unavailable.');
        }
        $event = $this->occurrences->forRegisteredConsumer($request->eventOccurrence, $this->consumerReference);
        if ($event->id->value !== $request->eventOccurrence->value || $event->purpose !== $request->purpose
            || ($event->relatedRecordReference !== null && $event->relatedRecordReference !== $request->itemReference)
            || ($event->relatedRecordReference === null && $event->id->value !== $request->itemReference)) {
            throw new InvalidArgumentException('Notification digest item source binding is unavailable.');
        }

        $recipientEvidence = DatabaseRow::string($collection, 'recipient_eligibility_evidence_reference');
        $this->consumers->forConsumer($this->consumerReference)->assertRecipientStillSelected(
            $request->eventOccurrence,
            \App\Shared\Identity\CanonicalIdentifier::fromString(DatabaseRow::string($collection, 'policy_version_id')),
            $request->recipientReference,
            $request->contextKind,
            $request->contextReference,
            $recipientEvidence,
        );

        $classificationEvidence = 'notification-classification.sha256:'.hash('sha256', implode("\0", [
            $event->id->value, $event->definitionId->value, (string) $event->definitionRevision,
            $event->definition->classification,
        ]));
        $after = [
            'collection_id' => $request->collection->value,
            'collection_revision' => DatabaseRow::integer($collection, 'revision'),
            'event_occurrence_id' => $event->id->value,
            'item_reference' => $request->itemReference,
            'recipient_reference' => $request->recipientReference,
            'context_kind' => $request->contextKind,
            'context_reference' => $request->contextReference,
            'purpose' => $request->purpose,
            'classification' => $event->definition->classification,
            'classification_evidence_reference' => $classificationEvidence,
            'recipient_eligibility_evidence_reference' => $recipientEvidence,
        ];
        $this->authority->verify($operation, $request->actor, [
            'collection_id' => $request->collection->value,
            'collection_revision' => DatabaseRow::integer($collection, 'revision'),
            'state' => $requiredState->value,
        ], $after, $request->reason);
        $authorizationEvidence = 'notification-digest-authorization.sha256:'.hash('sha256', json_encode([
            'actor' => $request->actor->value, 'consumer' => $this->consumerReference, ...$after,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return new NotificationDigestItemEligibilityEvidence(
            $request->collection->value,
            $event->id->value,
            $request->itemReference,
            $request->actor->value,
            $request->recipientReference,
            $request->contextKind,
            $request->contextReference,
            $request->purpose,
            $authorizationEvidence,
            $classificationEvidence,
            $recipientEvidence,
        );
    }
}
