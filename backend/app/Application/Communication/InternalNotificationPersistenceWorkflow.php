<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Atomically binds durable inbox persistence to the delivery attempt's internal evidence. */
final readonly class InternalNotificationPersistenceWorkflow
{
    public function __construct(
        private DatabaseInternalNotificationInboxWriter $inbox,
        private NotificationDeliveryLedger $deliveries,
    ) {}

    public function persist(
        CanonicalIdentifier $delivery,
        CanonicalIdentifier $attempt,
        CanonicalIdentifier $worker,
        RenderedMessage $message,
        CanonicalIdentifier $actor,
        string $reason,
    ): string {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Internal notification persistence requires its owning transaction.');
        }
        $boundAttempt = DB::table('communication_notification_delivery_attempts')
            ->where('id', $attempt->value)->first();
        if ($boundAttempt === null
            || DatabaseRow::string($boundAttempt, 'delivery_id') !== $delivery->value
            || DatabaseRow::string($boundAttempt, 'state') !== NotificationDeliveryAttemptState::Dispatching->value) {
            throw new InvalidArgumentException('Dispatching internal notification attempt is unavailable.');
        }

        $item = $this->inbox->persist($delivery, $worker, $message, $actor, $reason);
        $persistedAt = DB::table('communication_notification_inbox_items')->where('id', $item)->value('persisted_at');
        if (! is_string($persistedAt)) {
            throw new InvalidArgumentException('Internal notification persistence evidence is unavailable.');
        }
        $this->deliveries->recordEvidence(
            $attempt,
            NotificationDeliveryEvidenceType::InternalPersistenceConfirmed,
            'inbox-item.'.$item,
            null,
            CarbonImmutable::parse($persistedAt),
            $actor,
            $reason,
        );
        $this->deliveries->transitionAttempt(
            $attempt,
            DatabaseRow::integer($boundAttempt, 'revision'),
            NotificationDeliveryAttemptState::Closed,
            NotificationDeliveryAttemptOutcome::InternallyPersisted,
            $actor,
            $reason,
        );
        $deliveryRow = DB::table('communication_notification_deliveries')->where('id', $delivery->value)->first();
        if ($deliveryRow === null) {
            throw new InvalidArgumentException('Internal notification delivery is unavailable.');
        }
        $this->deliveries->transitionDelivery(
            $delivery,
            DatabaseRow::integer($deliveryRow, 'revision'),
            NotificationDeliveryState::Completed,
            $actor,
            $reason,
        );

        return $item;
    }
}
