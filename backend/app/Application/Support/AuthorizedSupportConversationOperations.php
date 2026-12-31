<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies exact ticket binding and central authority before appending a conversation projection. */
final readonly class AuthorizedSupportConversationOperations
{
    public function __construct(
        private SupportConversationLedger $ledger,
        private SupportTicketLedger $tickets,
        private AuthorityChangeGuard $authority,
        private SupportParticipantLedger $participants,
        private ExecutionTransaction $execution,
    ) {}

    public function append(
        CanonicalIdentifier $message,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        string $messageReference,
        SupportConversationProjection $projection,
        string $visibilityContextReference,
        ?string $recipientReference,
        CanonicalIdentifier $author,
        string $body,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use (
            $message, $ticket, $ticketRevision, $messageReference, $projection, $visibilityContextReference,
            $recipientReference, $author, $body, $idempotencyKey, $actor, $reason,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $ticketSnapshot = $this->tickets->snapshot($ticket);
            if (($ticketSnapshot['revision'] ?? null) !== $ticketRevision) {
                throw new InvalidArgumentException('Support ticket is unavailable or stale.');
            }
            $this->authority->verify('support_conversation.append', $actor, $ticketSnapshot, [
                'record_family' => 'support', 'record_type' => 'support_conversation_message',
                'record_id' => $message->value, 'ticket_id' => $ticket->value,
                'ticket_revision' => $ticketRevision, 'projection' => $projection->value,
                'visibility_context_reference' => $visibilityContextReference,
                'recipient_reference' => $recipientReference, 'author_reference' => $author->value,
            ], $reason);

            return $this->ledger->append(
                $message, $ticket, $ticketRevision, $messageReference, $projection,
                $visibilityContextReference, $recipientReference, $author, $body,
                $idempotencyKey, $actor, $reason,
            );
        });
    }

    /** Append a customer-visible reply with authorship derived from a current participant record. */
    public function appendReply(
        CanonicalIdentifier $message,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        string $messageReference,
        string $visibilityContextReference,
        CanonicalIdentifier $participant,
        string $participantReference,
        string $body,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $fingerprint = hash('sha256', json_encode([
            'message' => $message->value,
            'ticket' => $ticket->value,
            'ticket_revision' => $ticketRevision,
            'message_reference' => $messageReference,
            'visibility_context' => $visibilityContextReference,
            'participant' => $participant->value,
            'participant_reference' => $participantReference,
            'body' => $body,
            'actor' => $actor->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
        $outcome = $this->execution->execute(
            'support', 'support.conversation.reply', $ticket->value, $idempotencyKey,
            $fingerprint, $actor->value,
            function (string $attempt) use (
                $message, $ticket, $ticketRevision, $messageReference, $visibilityContextReference, $participant,
                $participantReference, $body, $idempotencyKey, $actor, $reason,
            ): ExecutionOutcome {
                [$authorRole, $ticketSnapshot] = $this->authorizeReply(
                    $message, $ticket, $ticketRevision, $visibilityContextReference,
                    $participant, $participantReference, $actor, $reason,
                );

                $this->ledger->append(
                    $message, $ticket, $ticketRevision, $messageReference, SupportConversationProjection::CustomerReply,
                    $visibilityContextReference, null, $participant, $body, $idempotencyKey, $actor, $reason,
                    $participant, $authorRole->value,
                );
                SupportNotificationExecutionContracts::record($this->execution,
                    $attempt,
                    $authorRole->notificationEvent(), [
                        'ticket_reference' => $ticketSnapshot['ticket_reference'],
                        'message_reference' => $messageReference,
                        'conversation_revision' => $ticketRevision,
                        'support_scope_reference' => $ticketSnapshot['scope_reference'],
                    ],
                );

                return new ExecutionOutcome('message:'.$message->value, ['outcome' => 'appended']);
            },
            null,
            false,
            function () use (
                $message, $ticket, $ticketRevision, $visibilityContextReference,
                $participant, $participantReference, $actor, $reason,
            ): void {
                $this->authorizeReply(
                    $message, $ticket, $ticketRevision, $visibilityContextReference,
                    $participant, $participantReference, $actor, $reason,
                );
            },
        );

        if ($outcome !== 'message:'.$message->value) {
            throw new InvalidArgumentException('Support conversation reply outcome is unavailable.');
        }

        return $message;
    }

    /** @return array{SupportConversationAuthorRole,array<string,string|int>} */
    private function authorizeReply(
        CanonicalIdentifier $message,
        CanonicalIdentifier $ticket,
        int $ticketRevision,
        string $visibilityContextReference,
        CanonicalIdentifier $participant,
        string $participantReference,
        CanonicalIdentifier $actor,
        string $reason,
    ): array {
        SecurityChangeFence::acquire();
        $participantSnapshot = $this->participants->assertCurrent(
            $participant, $ticket, $participantReference, 'support.conversation',
        );
        $authorRole = SupportConversationAuthorRole::fromParticipantRole(
            (string) ($participantSnapshot['participant_role'] ?? ''),
        );
        $ticketSnapshot = $this->tickets->snapshot($ticket);
        if (($ticketSnapshot['revision'] ?? null) !== $ticketRevision) {
            throw new InvalidArgumentException('Support ticket is unavailable or stale.');
        }
        $this->authority->verify('support_conversation.reply', $actor, $ticketSnapshot, [
            'record_family' => 'support', 'record_type' => 'support_conversation_message',
            'record_id' => $message->value, 'ticket_id' => $ticket->value,
            'ticket_revision' => $ticketRevision, 'projection' => SupportConversationProjection::CustomerReply->value,
            'visibility_context_reference' => $visibilityContextReference, 'recipient_reference' => null,
            'author_reference' => $participant->value, 'author_participant_id' => $participant->value,
            'author_participant_role' => $authorRole->value, 'author_kind' => $authorRole->name,
            'participant_reference' => $participantSnapshot['participant_reference'] ?? null,
            'participant_scope_reference' => $participantSnapshot['scope_reference'] ?? null,
            'participant_purpose' => $participantSnapshot['purpose'] ?? null,
            'participant_classification' => $participantSnapshot['classification'] ?? null,
            'participant_revision' => $participantSnapshot['revision'] ?? null,
        ], $reason);

        return [$authorRole, $ticketSnapshot];
    }
}
