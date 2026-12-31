<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Recovers committed Support SLA facts whose common notification occurrence was not recorded. */
final readonly class SupportSlaNotificationProjectionReconciler
{
    public function __construct(private SupportNotificationEventOccurrenceProjector $projector) {}

    public function reconcileWarnings(
        CanonicalIdentifier $actor,
        string $reason,
        int $limit = 100,
    ): SupportSlaNotificationProjectionBatch {
        if ($limit < 1 || $limit > 500 || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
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

        return new SupportSlaNotificationProjectionBatch($projected, $deferred);
    }

    public function reconcileBreaches(
        CanonicalIdentifier $actor,
        string $reason,
        int $limit = 100,
    ): SupportSlaNotificationProjectionBatch {
        if ($limit < 1 || $limit > 500 || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support SLA breach reconciliation request is unavailable.');
        }

        $measurementIds = DB::table('support_ticket_sla_measurements as measurement')
            ->where('measurement.outcome', 'breached')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.correlation_reference', 'measurement.id')
                    ->where('occurrence.code', 'support.ticket.sla_breach');
            })
            ->orderBy('measurement.event_at')->orderBy('measurement.id')->limit($limit)->pluck('measurement.id');

        $projected = [];
        $deferred = [];
        foreach ($measurementIds as $measurementId) {
            if (! is_string($measurementId)) {
                throw new InvalidArgumentException('Support SLA measurement identity is unavailable.');
            }
            $measurement = CanonicalIdentifier::fromString($measurementId);
            try {
                DB::transaction(function () use ($measurement, $actor, $reason): void {
                    SecurityChangeFence::acquire();
                    if ($this->projector->projectSlaBreach($measurement, $actor, $reason) === null) {
                        throw new InvalidArgumentException('Support SLA breach is not eligible for projection.');
                    }
                }, 3);
                $projected[] = $measurement;
            } catch (InvalidArgumentException) {
                $deferred[] = $measurement;
            }
        }

        return new SupportSlaNotificationProjectionBatch($projected, $deferred);
    }
}
