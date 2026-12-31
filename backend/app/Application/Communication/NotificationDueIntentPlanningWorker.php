<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Claims due notification work and materializes recipient-bound deliveries atomically; it never dispatches externally. */
final readonly class NotificationDueIntentPlanningWorker
{
    public function __construct(
        private NotificationWorkerClaimCoordinator $claims,
        private NotificationIntentDeliveryPlanExecution $plans,
    ) {}

    /**
     * @return list<array{occurrence:CanonicalIdentifier,intent:CanonicalIdentifier,deliveries:list<CanonicalIdentifier>}>
     */
    public function planDue(
        CanonicalIdentifier $worker,
        CarbonImmutable $leaseUntil,
        string $reason,
        int $limit = 50,
    ): array {
        return DB::transaction(function () use ($worker, $leaseUntil, $reason, $limit): array {
            $claimed = $this->claims->claimDueOccurrenceIntents($worker, $leaseUntil, $reason, $limit);
            $planned = [];
            foreach ($claimed as $pair) {
                $deliveries = $this->plans->execute($pair['intent'], $worker, $reason);
                $planned[] = [
                    'occurrence' => $pair['occurrence'],
                    'intent' => $pair['intent'],
                    'deliveries' => $deliveries,
                ];
            }

            return $planned;
        }, 3);
    }
}
