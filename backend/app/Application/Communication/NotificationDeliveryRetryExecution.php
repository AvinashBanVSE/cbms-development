<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Executes a controlled retry under the exact immutable policy version bound to its delivery. */
final readonly class NotificationDeliveryRetryExecution
{
    public function __construct(
        private NotificationDeliveryLedger $deliveries,
        private NotificationPolicyDraftStore $policies,
    ) {}

    public function requeueAfterDefiniteOutcome(
        CanonicalIdentifier $delivery,
        int $expectedRevision,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use ($delivery, $expectedRevision, $actor, $reason): int {
            $row = DB::table('communication_notification_deliveries')->where('id', $delivery->value)
                ->lockForUpdate()->first(['revision', 'policy_version_id']);
            if ($row === null || DatabaseRow::integer($row, 'revision') !== $expectedRevision) {
                throw new InvalidArgumentException('Notification delivery is unavailable or stale for controlled retry.');
            }
            $policyVersion = DatabaseRow::nullableString($row, 'policy_version_id');
            if ($policyVersion === null) {
                throw new InvalidArgumentException('Notification delivery has no bound policy version for controlled retry.');
            }

            return $this->deliveries->requeueAfterDefiniteOutcome(
                $delivery,
                $expectedRevision,
                $this->policies->deliveryRetryPolicyForVersion(CanonicalIdentifier::fromString($policyVersion)),
                $actor,
                $reason,
            );
        }, 3);
    }
}
