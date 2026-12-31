<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies exact closed-ticket and central authority binding before feedback submission. */
final readonly class AuthorizedSupportFeedbackOperations
{
    public function __construct(
        private SupportFeedbackLedger $ledger,
        private SupportTicketLedger $tickets,
        private AuthorityChangeGuard $authority,
    ) {}

    public function submit(
        CanonicalIdentifier $feedback,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        CanonicalIdentifier $respondent,
        int $rating,
        ?string $comment,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        if ($actor->value !== $respondent->value) {
            throw new InvalidArgumentException('Support feedback operation is unavailable.');
        }

        return DB::transaction(function () use (
            $feedback, $ticket, $ticketRevision, $respondent, $rating, $comment, $idempotencyKey, $actor, $reason,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $ticketSnapshot = $this->tickets->snapshot($ticket);
            if (($ticketSnapshot['revision'] ?? null) !== $ticketRevision) {
                throw new InvalidArgumentException('Support ticket is unavailable or stale.');
            }
            $this->authority->verify('support_feedback.submit', $actor, $ticketSnapshot, [
                'record_family' => 'support', 'record_type' => 'support_feedback', 'record_id' => $feedback->value,
                'ticket_id' => $ticket->value, 'ticket_revision' => $ticketRevision,
                'ticket_state' => $ticketSnapshot['state'] ?? null, 'respondent_reference' => $respondent->value,
                'rating' => $rating,
            ], $reason);

            return $this->ledger->submit(
                $feedback, $ticket, $ticketRevision, $respondent, $rating, $comment,
                $idempotencyKey, $actor, $reason,
            );
        });
    }
}
