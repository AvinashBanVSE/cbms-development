<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Security\SecurityEventContracts;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Recovers committed security outbox events missing from the shared occurrence ledger. */
final readonly class SecurityNotificationEventProjectionReconciler
{
    private const EVENTS = [
        SecurityEventContracts::LOGIN_SUCCEEDED,
        SecurityEventContracts::TOKEN_REPLAY,
        SecurityEventContracts::SESSIONS_LOGGED_OUT_ALL,
        SecurityEventContracts::SESSIONS_LOGGED_OUT_OTHERS,
        SecurityEventContracts::SESSION_LOGGED_OUT,
        SecurityEventContracts::SESSION_REVOKED,
        SecurityEventContracts::SUSPICIOUS_SESSION_REPORTED,
        SecurityEventContracts::PASSWORD_CHANGED,
        SecurityEventContracts::AUTHENTICATOR_CHANGED,
        SecurityEventContracts::RECOVERY_INITIATED,
        SecurityEventContracts::RECOVERY_COMPLETED,
    ];

    public function __construct(private SecurityNotificationEventOccurrenceProjector $projector) {}

    public function reconcile(CanonicalIdentifier $actor, string $reason, int $limit = 100): SecurityNotificationProjectionBatch
    {
        if ($limit < 1 || $limit > 500 || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Security notification projection reconciliation request is unavailable.');
        }

        $outboxIds = DB::table('durable_outbox as outbox')->where('outbox.owner', 'security')
            ->whereIn('outbox.event', self::EVENTS)
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.id', 'outbox.id');
            })
            ->orderBy('outbox.created_at')->orderBy('outbox.id')->limit($limit)->pluck('outbox.id');

        $projected = [];
        $deferred = [];
        foreach ($outboxIds as $outboxId) {
            if (! is_string($outboxId)) {
                throw new InvalidArgumentException('Security notification outbox identity is unavailable.');
            }
            $outbox = CanonicalIdentifier::fromString($outboxId);
            try {
                DB::transaction(function () use ($outbox, $actor, $reason): void {
                    SecurityChangeFence::acquire();
                    $this->projector->project($outbox, $actor, $reason);
                }, 3);
                $projected[] = $outbox;
            } catch (InvalidArgumentException) {
                // Preserve incomplete records for a later pass while processing independent events.
                $deferred[] = $outbox;
            }
        }

        return new SecurityNotificationProjectionBatch($projected, $deferred);
    }
}
