<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Coordinates scheduler/planner/delivery claims without dispatching or changing business records. */
final class NotificationWorkerClaimCoordinator
{
    public function __construct(
        private readonly NotificationTimingLedger $timing,
        private readonly NotificationDeliveryLedger $deliveries,
    ) {}

    /** @return array{occurrence_revision:int,intent_revision:int} */
    public function claimOccurrenceAndIntent(
        CanonicalIdentifier $occurrence,
        CanonicalIdentifier $intent,
        CanonicalIdentifier $worker,
        CarbonImmutable $occurrenceLeaseUntil,
        CarbonImmutable $intentLeaseUntil,
        string $reason,
    ): array {
        $this->requireTransaction();
        $this->requireReason($reason);
        $intentRow = DB::table('communication_notification_intents')->where('id', $intent->value)
            ->lockForUpdate()->first();
        // Keep the paired path in the same intent -> occurrence lock order as claimIntent().
        $occurrenceRow = DB::table('communication_notification_schedule_occurrences')
            ->where('id', $occurrence->value)->lockForUpdate()->first();
        if ($occurrenceRow === null || $intentRow === null
            || DatabaseRow::string($intentRow, 'occurrence_id') !== $occurrence->value
            || DatabaseRow::string($intentRow, 'policy_version_id') !== DatabaseRow::string($occurrenceRow, 'policy_version_id')
            || DatabaseRow::string($intentRow, 'state') !== NotificationIntentState::Pending->value) {
            throw new InvalidArgumentException('Notification occurrence and intent claim binding is unavailable.');
        }
        $occurrenceRevision = $this->timing->claimOccurrence(
            $occurrence, $worker, $occurrenceLeaseUntil, $reason,
        );
        $intentRevision = $this->timing->claimIntent(
            $intent, $worker, $intentLeaseUntil, $reason,
        );

        return ['occurrence_revision' => $occurrenceRevision, 'intent_revision' => $intentRevision];
    }

    /** @return list<array{occurrence:CanonicalIdentifier,intent:CanonicalIdentifier,occurrence_revision:int,intent_revision:int}> */
    public function claimDueOccurrenceIntents(
        CanonicalIdentifier $worker,
        CarbonImmutable $leaseUntil,
        string $reason,
        int $limit = 50,
    ): array {
        $this->requireTransaction();
        $this->requireReason($reason);
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Notification occurrence claim limit is unavailable.');
        }
        $now = CarbonImmutable::now('UTC');
        if ($leaseUntil->lessThanOrEqualTo($now)) {
            throw new InvalidArgumentException('Notification occurrence claim lease is unavailable.');
        }

        // Lock the intent first to preserve the lifecycle's intent -> occurrence
        // lock order. A joined occurrence is revalidated by claimOccurrenceAndIntent.
        $rows = DB::table('communication_notification_intents as intents')
            ->join('communication_notification_schedule_occurrences as occurrences',
                'occurrences.id', '=', 'intents.occurrence_id')
            ->where('intents.state', NotificationIntentState::Pending->value)
            ->whereNull('intents.claimed_by')->whereNull('intents.claimed_until')
            ->where('occurrences.state', NotificationScheduleOccurrenceState::Pending->value)
            ->where('occurrences.scheduled_for', '<=', $now)
            ->where(static function ($query) use ($now): void {
                $query->whereNull('occurrences.eligible_from')->orWhere('occurrences.eligible_from', '<=', $now);
            })
            ->where(static function ($query) use ($now): void {
                $query->whereNull('occurrences.valid_until')->orWhere('occurrences.valid_until', '>', $now);
            })
            ->whereColumn('intents.policy_version_id', 'occurrences.policy_version_id')
            // Digest occurrences require collection membership and per-item
            // disclosure revalidation; the ordinary intent planner must not
            // claim them as one-delivery-per-event work.
            ->whereNotExists(static function ($query): void {
                $query->select(DB::raw('1'))
                    ->from('communication_notification_policy_versions as policy_versions')
                    ->whereColumn('policy_versions.id', 'intents.policy_version_id')
                    ->whereRaw("policy_versions.configuration->>'timing' = ?", ['digest']);
            })
            ->whereNotExists(static function ($query): void {
                $query->select(DB::raw('1'))
                    ->from('communication_notification_intents as other_intents')
                    ->whereColumn('other_intents.occurrence_id', 'occurrences.id')
                    ->whereColumn('other_intents.id', '<>', 'intents.id');
            })
            ->orderBy('occurrences.scheduled_for')->orderBy('intents.id')
            ->limit($limit)->lock('FOR UPDATE OF intents SKIP LOCKED')
            ->get(['occurrences.id as occurrence_id', 'intents.id as intent_id']);

        $claimed = [];
        foreach ($rows as $row) {
            $occurrence = CanonicalIdentifier::fromString(DatabaseRow::string($row, 'occurrence_id'));
            $intent = CanonicalIdentifier::fromString(DatabaseRow::string($row, 'intent_id'));
            $revisions = $this->claimOccurrenceAndIntent(
                $occurrence, $intent, $worker, $leaseUntil, $leaseUntil, $reason,
            );
            $claimed[] = [
                'occurrence' => $occurrence,
                'intent' => $intent,
                'occurrence_revision' => $revisions['occurrence_revision'],
                'intent_revision' => $revisions['intent_revision'],
            ];
        }

        return $claimed;
    }

    public function claimDeliveryForCompletedIntent(
        CanonicalIdentifier $delivery,
        CanonicalIdentifier $worker,
        CarbonImmutable $leaseUntil,
        string $reason,
    ): int {
        $this->requireTransaction();
        $this->requireReason($reason);
        $deliveryRow = DB::table('communication_notification_deliveries')->where('id', $delivery->value)
            ->lockForUpdate()->first();
        if ($deliveryRow === null || DatabaseRow::nullableString($deliveryRow, 'source_intent_id') === null) {
            throw new InvalidArgumentException('Notification delivery claim binding is unavailable.');
        }
        $deliveryIntent = DatabaseRow::string($deliveryRow, 'source_intent_id');
        $deliveryOccurrence = DatabaseRow::string($deliveryRow, 'source_occurrence_id');
        $deliveryPolicyVersion = DatabaseRow::string($deliveryRow, 'policy_version_id');
        $intentRow = DB::table('communication_notification_intents')->where('id', $deliveryIntent)
            ->lockForUpdate()->first();
        if ($intentRow === null || DatabaseRow::string($intentRow, 'state') !== NotificationIntentState::Completed->value
            || DatabaseRow::string($intentRow, 'occurrence_id') !== $deliveryOccurrence
            || DatabaseRow::string($intentRow, 'policy_version_id') !== $deliveryPolicyVersion) {
            throw new InvalidArgumentException('Completed notification intent is unavailable for delivery claim.');
        }

        return $this->deliveries->claimPending($delivery, $worker, $leaseUntil, $reason);
    }

    /** @return list<array{delivery:CanonicalIdentifier,revision:int}> */
    public function claimDueRetries(
        CanonicalIdentifier $worker,
        CarbonImmutable $leaseUntil,
        string $reason,
        int $limit = 50,
    ): array {
        $this->requireTransaction();
        $this->requireReason($reason);
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('Notification retry claim limit is unavailable.');
        }
        $now = CarbonImmutable::now('UTC');
        if ($leaseUntil->lessThanOrEqualTo($now)) {
            throw new InvalidArgumentException('Notification delivery claim lease is unavailable.');
        }

        $rows = DB::table('communication_notification_deliveries')
            ->where('state', NotificationDeliveryState::Pending->value)
            ->whereNotNull('next_retry_at')->where('next_retry_at', '<=', $now)
            ->where(static function ($query) use ($now): void {
                $query->whereNull('valid_until')->orWhere('valid_until', '>', $now);
            })
            ->orderBy('next_retry_at')->orderBy('created_at')->orderBy('id')
            ->limit($limit)->lock('FOR UPDATE SKIP LOCKED')->get(['id']);

        $claimed = [];
        foreach ($rows as $row) {
            $delivery = CanonicalIdentifier::fromString(DatabaseRow::string($row, 'id'));
            $revision = $this->deliveries->claimPending($delivery, $worker, $leaseUntil, $reason);
            $claimed[] = ['delivery' => $delivery, 'revision' => $revision];
        }

        return $claimed;
    }

    /** @return array{occurrence_revision:int,intent_revision:int} */
    public function releaseExpiredOccurrenceAndIntent(
        CanonicalIdentifier $occurrence,
        int $expectedOccurrenceRevision,
        CanonicalIdentifier $intent,
        int $expectedIntentRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        $this->requireTransaction();
        $this->requireReason($reason);
        $intentRow = DB::table('communication_notification_intents')
            ->where('id', $intent->value)->lockForUpdate()->first();
        // Recovery must use the same intent -> occurrence lock order as claimIntent().
        $occurrenceRow = DB::table('communication_notification_schedule_occurrences')
            ->where('id', $occurrence->value)->lockForUpdate()->first();
        $occurrenceClaimedBy = $occurrenceRow === null ? null : DatabaseRow::nullableString($occurrenceRow, 'claimed_by');
        $intentClaimedBy = $intentRow === null ? null : DatabaseRow::nullableString($intentRow, 'claimed_by');
        $occurrenceClaimedUntil = $occurrenceRow === null ? null : DatabaseRow::nullableString($occurrenceRow, 'claimed_until');
        $intentClaimedUntil = $intentRow === null ? null : DatabaseRow::nullableString($intentRow, 'claimed_until');
        if ($occurrenceRow === null || $intentRow === null
            || DatabaseRow::string($intentRow, 'occurrence_id') !== $occurrence->value
            || DatabaseRow::string($intentRow, 'policy_version_id') !== DatabaseRow::string($occurrenceRow, 'policy_version_id')
            || DatabaseRow::string($occurrenceRow, 'state') !== NotificationScheduleOccurrenceState::Processing->value
            || DatabaseRow::string($intentRow, 'state') !== NotificationIntentState::Processing->value
            || DatabaseRow::integer($occurrenceRow, 'revision') !== $expectedOccurrenceRevision
            || DatabaseRow::integer($intentRow, 'revision') !== $expectedIntentRevision
            || $occurrenceClaimedBy === null || $intentClaimedBy === null
            || $occurrenceClaimedBy !== $intentClaimedBy
            || $occurrenceClaimedUntil === null || $intentClaimedUntil === null
            || CarbonImmutable::parse($occurrenceClaimedUntil)->greaterThan(CarbonImmutable::now())
            || CarbonImmutable::parse($intentClaimedUntil)->greaterThan(CarbonImmutable::now())) {
            throw new InvalidArgumentException('Expired notification occurrence and intent claims are unavailable or stale.');
        }

        return [
            'occurrence_revision' => $this->timing->releaseExpiredOccurrence(
                $occurrence, $expectedOccurrenceRevision, $actor, $reason,
            ),
            'intent_revision' => $this->timing->releaseExpiredIntent(
                $intent, $expectedIntentRevision, $actor, $reason,
            ),
        ];
    }

    /** Expires a pending occurrence and its pending intent together at the validity boundary. */
    /** @return array{occurrence_revision:int|null,intent_revision:int|null} */
    public function expirePendingOccurrenceAndIntentIfDue(
        CanonicalIdentifier $occurrence,
        int $expectedOccurrenceRevision,
        CanonicalIdentifier $intent,
        int $expectedIntentRevision,
        CarbonImmutable $now,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        $this->requireTransaction();
        $this->requireReason($reason);
        $intentRow = DB::table('communication_notification_intents')
            ->where('id', $intent->value)->lockForUpdate()->first();
        // Expiry must use the same intent -> occurrence lock order as claimIntent().
        $occurrenceRow = DB::table('communication_notification_schedule_occurrences')
            ->where('id', $occurrence->value)->lockForUpdate()->first();
        if ($occurrenceRow === null || $intentRow === null
            || DatabaseRow::string($intentRow, 'occurrence_id') !== $occurrence->value
            || DatabaseRow::string($intentRow, 'policy_version_id') !== DatabaseRow::string($occurrenceRow, 'policy_version_id')
            || DatabaseRow::integer($occurrenceRow, 'revision') !== $expectedOccurrenceRevision
            || DatabaseRow::integer($intentRow, 'revision') !== $expectedIntentRevision) {
            throw new InvalidArgumentException('Notification expiry binding is unavailable or stale.');
        }
        $intentState = DatabaseRow::string($intentRow, 'state');
        $occurrenceState = DatabaseRow::string($occurrenceRow, 'state');
        if ($intentState !== NotificationIntentState::Pending->value
            || ! in_array($occurrenceState, [
                NotificationScheduleOccurrenceState::Pending->value,
                NotificationScheduleOccurrenceState::Expired->value,
            ], true)) {
            return ['occurrence_revision' => null, 'intent_revision' => null];
        }

        $occurrenceRevision = $this->timing->expireOccurrenceIfDue(
            $occurrence, $expectedOccurrenceRevision, $now, $actor, $reason,
        );
        $intentRevision = $occurrenceRevision === null
            && $occurrenceState !== NotificationScheduleOccurrenceState::Expired->value
            ? null
            : $this->timing->expireIntentForExpiredOccurrence(
                $intent, $expectedIntentRevision, $actor, $reason,
            );

        return ['occurrence_revision' => $occurrenceRevision, 'intent_revision' => $intentRevision];
    }

    public function expirePendingDeliveryIfDue(
        CanonicalIdentifier $delivery,
        int $expectedRevision,
        CarbonImmutable $now,
        CanonicalIdentifier $actor,
        string $reason,
    ): ?int {
        $this->requireTransaction();
        $this->requireReason($reason);

        return $this->deliveries->expirePendingIfDue($delivery, $expectedRevision, $now, $actor, $reason);
    }

    public function prepareClaimedAttempt(
        CanonicalIdentifier $delivery,
        int $expectedDeliveryRevision,
        CanonicalIdentifier $worker,
        CanonicalIdentifier $actor,
        string $reason,
        ?ProviderRouteSelectionCandidate $route = null,
    ): CanonicalIdentifier {
        $this->requireTransaction();
        $this->requireReason($reason);
        $this->assertLiveDeliveryClaim($delivery, $expectedDeliveryRevision, $worker);

        return $this->deliveries->prepareAttempt($delivery, $expectedDeliveryRevision, $actor, $reason, $route);
    }

    /**
     * Resolves an exact caller-authorized route scope while holding the live delivery claim,
     * then persists the route binding with the prepared attempt in the same transaction.
     * The context must come from the policy/event scope authority; recipient context is not
     * promoted to provider tenant scope here.
     */
    public function prepareClaimedAttemptWithRouteResolution(
        CanonicalIdentifier $delivery,
        int $expectedDeliveryRevision,
        CanonicalIdentifier $worker,
        CanonicalIdentifier $actor,
        string $reason,
        NotificationProviderRouteResolver $routes,
        string $routeContextKind,
        CanonicalIdentifier $routeContextId,
    ): CanonicalIdentifier {
        $this->requireTransaction();
        $this->requireReason($reason);
        $this->assertLiveDeliveryClaim($delivery, $expectedDeliveryRevision, $worker);
        $row = DB::table('communication_notification_deliveries')->where('id', $delivery->value)
            ->sharedLock()->first(['channel', 'purpose']);
        if ($row === null) {
            throw new InvalidArgumentException('Notification delivery route binding is unavailable.');
        }
        $channelValue = DatabaseRow::string($row, 'channel');
        $channel = ProviderChannel::tryFrom($channelValue);
        if ($channel === null) {
            throw new InvalidArgumentException('Notification delivery route binding is unavailable.');
        }
        $route = $routes->resolve($channel, DatabaseRow::string($row, 'purpose'), $routeContextKind, $routeContextId);
        if ($route->channel !== $channel || $route->purpose !== DatabaseRow::string($row, 'purpose')
            || $route->contextKind !== $routeContextKind || $route->contextId->value !== $routeContextId->value) {
            throw new InvalidArgumentException('Notification delivery route binding is unavailable.');
        }

        return $this->deliveries->prepareAttempt($delivery, $expectedDeliveryRevision, $actor, $reason, $route);
    }

    public function beginClaimedAttempt(
        CanonicalIdentifier $attempt,
        int $expectedAttemptRevision,
        int $expectedDeliveryRevision,
        CanonicalIdentifier $worker,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $this->requireTransaction();
        $this->requireReason($reason);
        $attemptRow = DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)
            ->first(['delivery_id']);
        if ($attemptRow === null) {
            throw new InvalidArgumentException('Notification attempt is unavailable for worker begin.');
        }
        $this->assertLiveDeliveryClaim(
            CanonicalIdentifier::fromString(DatabaseRow::string($attemptRow, 'delivery_id')),
            $expectedDeliveryRevision,
            $worker,
        );

        return $this->deliveries->beginAttempt($attempt, $expectedAttemptRevision, $actor, $reason);
    }

    private function assertLiveDeliveryClaim(
        CanonicalIdentifier $delivery,
        int $expectedRevision,
        CanonicalIdentifier $worker,
    ): void {
        $row = DB::table('communication_notification_deliveries')->where('id', $delivery->value)
            ->lockForUpdate()->first();
        if ($row === null || DatabaseRow::string($row, 'state') !== NotificationDeliveryState::Processing->value
            || DatabaseRow::integer($row, 'revision') !== $expectedRevision
            || DatabaseRow::nullableString($row, 'claimed_by') !== $worker->value
            || DatabaseRow::nullableString($row, 'claimed_until') === null
            || CarbonImmutable::parse(DatabaseRow::string($row, 'claimed_until'))->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw new InvalidArgumentException('Live notification delivery claim is unavailable or stale.');
        }
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Notification worker claim work requires its owning transaction.');
        }
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Notification worker claim reason is invalid.');
        }
    }
}
