<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Recovers committed SLA warnings whose common notification occurrence was not recorded. */
final readonly class SupportSlaWarningNotificationProjectionReconciler
{
    public function __construct(private SupportNotificationEventOccurrenceProjector $projector) {}

    public function reconcile(
        CanonicalIdentifier $actor,
        string $reason,
        int $limit = 100,
    ): SupportSlaWarningNotificationProjectionBatch {
        if ($limit < 1 || $limit > 500 || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500) {
            throw new InvalidArgumentException('Support SLA warning reconciliation request is unavailable.');
        }

        $warningIds = DB::table('support_ticket_sla_warnings as warning')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.correlation_reference', 'warning.id')
                    ->where('occurrence.code', 'support.ticket.sla_warning');
            })
            ->orderBy('warning.reached_at')->orderBy('warning.id')->limit($limit)->pluck('warning.id');

        $projected = [];
        $deferred = [];
        foreach ($warningIds as $warningId) {
            if (! is_string($warningId)) {
                throw new InvalidArgumentException('Support SLA warning identity is unavailable.');
            }
            $warning = CanonicalIdentifier::fromString($warningId);
            try {
                DB::transaction(function () use ($warning, $actor, $reason): void {
                    SecurityChangeFence::acquire();
                    $this->projector->projectSlaWarning($warning, $actor, $reason);
                }, 3);
                $projected[] = $warning;
            } catch (InvalidArgumentException) {
                // Keep the record eligible for a later pass while allowing other warnings to proceed.
                $deferred[] = $warning;
            }
        }

        return new SupportSlaWarningNotificationProjectionBatch($projected, $deferred);
    }
}
