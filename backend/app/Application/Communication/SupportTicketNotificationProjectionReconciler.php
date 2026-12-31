<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Recovers supported Support ticket lifecycle histories missing a notification occurrence. */
final readonly class SupportTicketNotificationProjectionReconciler
{
    private const EVENT_STATES = ['submitted', 'awaiting_customer', 'resolved', 'closed', 'cancelled', 'rejected'];

    public function __construct(private SupportNotificationEventOccurrenceProjector $projector) {}

    public function reconcile(CanonicalIdentifier $actor, string $reason, int $limit = 100): SupportTicketNotificationProjectionBatch
    {
        if ($limit < 1 || $limit > 500 || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support ticket notification reconciliation request is unavailable.');
        }

        $histories = DB::table('support_ticket_history as history')
            ->where(function ($query): void {
                $query->whereIn('history.to_state', self::EVENT_STATES)
                    ->orWhere(function ($reopen): void {
                        $reopen->where('history.from_state', 'resolved')->where('history.to_state', 'in_progress');
                    });
            })
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.id', 'history.id');
            })
            ->orderBy('history.recorded_at')->orderBy('history.id')->limit($limit)->pluck('history.id');

        $projected = [];
        $deferred = [];
        foreach ($histories as $historyId) {
            if (! is_string($historyId)) {
                throw new InvalidArgumentException('Support ticket notification history identity is unavailable.');
            }
            $history = CanonicalIdentifier::fromString($historyId);
            try {
                DB::transaction(function () use ($history, $actor, $reason): void {
                    SecurityChangeFence::acquire();
                    $this->projector->project($history, $actor, $reason);
                }, 3);
                $projected[] = $history;
            } catch (InvalidArgumentException) {
                // Keep histories without a currently valid projection eligible for a later pass.
                $deferred[] = $history;
            }
        }

        return new SupportTicketNotificationProjectionBatch($projected, $deferred);
    }

    /** Recover only currently active assignments; ended intervals do not create stale notifications. */
    public function reconcileAssignments(
        CanonicalIdentifier $actor,
        string $reason,
        int $limit = 100,
    ): SupportTicketNotificationProjectionBatch {
        if ($limit < 1 || $limit > 500 || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support ticket notification reconciliation request is unavailable.');
        }

        $histories = DB::table('support_ticket_responsibility_history as history')
            ->join('support_ticket_responsibilities as responsibility',
                'responsibility.id', '=', 'history.responsibility_id')
            ->where('history.action', 'assigned')->whereNull('responsibility.ended_at')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.id', 'history.id');
            })
            ->orderBy('history.recorded_at')->orderBy('history.id')->limit($limit)->pluck('history.id');

        $projected = [];
        $deferred = [];
        foreach ($histories as $historyId) {
            if (! is_string($historyId)) {
                throw new InvalidArgumentException('Support ticket assignment history identity is unavailable.');
            }
            $history = CanonicalIdentifier::fromString($historyId);
            try {
                DB::transaction(function () use ($history, $actor, $reason): void {
                    SecurityChangeFence::acquire();
                    $this->projector->projectResponsibility($history, $actor, $reason);
                }, 3);
                $projected[] = $history;
            } catch (InvalidArgumentException) {
                $deferred[] = $history;
            }
        }

        return new SupportTicketNotificationProjectionBatch($projected, $deferred);
    }

    /** Recover customer-facing replies only while their exact Support participant remains current. */
    public function reconcileConversationMessages(
        CanonicalIdentifier $actor,
        string $reason,
        int $limit = 100,
    ): SupportTicketNotificationProjectionBatch {
        if ($limit < 1 || $limit > 500 || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support ticket notification reconciliation request is unavailable.');
        }

        $messages = DB::table('support_ticket_messages as message')
            ->join('support_ticket_participants as participant', 'participant.id', '=', 'message.author_participant_id')
            ->where('message.projection', 'customer_reply')
            ->where('participant.purpose', 'support.conversation')->whereNull('participant.revoked_at')
            ->whereColumn('participant.ticket_id', 'message.ticket_id')
            ->whereColumn('participant.participant_role', 'message.author_participant_role')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.id', 'message.id');
            })
            ->orderBy('message.recorded_at')->orderBy('message.id')->limit($limit)->pluck('message.id');

        $projected = [];
        $deferred = [];
        foreach ($messages as $messageId) {
            if (! is_string($messageId)) {
                throw new InvalidArgumentException('Support conversation notification identity is unavailable.');
            }
            $message = CanonicalIdentifier::fromString($messageId);
            try {
                $wasProjected = DB::transaction(function () use ($message, $actor, $reason): bool {
                    SecurityChangeFence::acquire();

                    return $this->projector->projectConversationMessage($message, $actor, $reason) !== null;
                }, 3);
                if ($wasProjected) {
                    $projected[] = $message;
                } else {
                    $deferred[] = $message;
                }
            } catch (InvalidArgumentException) {
                $deferred[] = $message;
            }
        }

        return new SupportTicketNotificationProjectionBatch($projected, $deferred);
    }

    public function reconcileEscalations(
        CanonicalIdentifier $actor,
        string $reason,
        int $limit = 100,
    ): SupportTicketNotificationProjectionBatch {
        $this->validateRequest($reason, $limit);
        $ids = DB::table('support_escalation_history as history')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.id', 'history.id');
            })
            ->orderBy('history.recorded_at')->orderBy('history.id')->limit($limit)->pluck('history.id');

        return $this->projectHistories($ids, $actor, $reason,
            fn (CanonicalIdentifier $history): ?CanonicalIdentifier => $this->projector->projectEscalation(
                $history, $actor, $reason,
            ));
    }

    public function reconcileMajorIncidents(
        CanonicalIdentifier $actor,
        string $reason,
        int $limit = 100,
    ): SupportTicketNotificationProjectionBatch {
        $this->validateRequest($reason, $limit);
        $ids = DB::table('support_major_incident_history as history')
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.id', 'history.id');
            })
            ->orderBy('history.recorded_at')->orderBy('history.id')->limit($limit)->pluck('history.id');

        return $this->projectHistories($ids, $actor, $reason,
            fn (CanonicalIdentifier $history): ?CanonicalIdentifier => $this->projector->projectMajorIncident(
                $history, $actor, $reason,
            ));
    }

    public function reconcileRequestDecisions(
        CanonicalIdentifier $actor,
        string $reason,
        int $limit = 100,
    ): SupportTicketNotificationProjectionBatch {
        $this->validateRequest($reason, $limit);
        $ids = DB::table('support_internal_assistance_request_history as history')
            ->where('history.from_state', 'submitted')->whereIn('history.to_state', ['accepted', 'rejected'])
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')->from('communication_event_occurrences as occurrence')
                    ->whereColumn('occurrence.id', 'history.id');
            })
            ->orderBy('history.recorded_at')->orderBy('history.id')->limit($limit)->pluck('history.id');

        return $this->projectHistories($ids, $actor, $reason,
            fn (CanonicalIdentifier $history): ?CanonicalIdentifier => $this->projector->projectRequestDecision(
                $history, $actor, $reason,
            ));
    }

    /** @param iterable<mixed> $ids @param callable(CanonicalIdentifier):?CanonicalIdentifier $project */
    private function projectHistories(
        iterable $ids,
        CanonicalIdentifier $actor,
        string $reason,
        callable $project,
    ): SupportTicketNotificationProjectionBatch {
        $projected = [];
        $deferred = [];
        foreach ($ids as $id) {
            if (! is_string($id)) {
                throw new InvalidArgumentException('Support notification history identity is unavailable.');
            }
            $history = CanonicalIdentifier::fromString($id);
            try {
                $result = DB::transaction(function () use ($history, $project): ?CanonicalIdentifier {
                    SecurityChangeFence::acquire();

                    return $project($history);
                }, 3);
                if ($result === null) {
                    $deferred[] = $history;
                } else {
                    $projected[] = $history;
                }
            } catch (InvalidArgumentException) {
                $deferred[] = $history;
            }
        }

        return new SupportTicketNotificationProjectionBatch($projected, $deferred);
    }

    private function validateRequest(string $reason, int $limit): void
    {
        if ($limit < 1 || $limit > 500 || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support ticket notification reconciliation request is unavailable.');
        }
    }
}
