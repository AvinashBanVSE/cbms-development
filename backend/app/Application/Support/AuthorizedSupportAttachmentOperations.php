<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Applies central authority and exact ticket/attachment binding before attachment mutation. */
final readonly class AuthorizedSupportAttachmentOperations
{
    public function __construct(
        private SupportAttachmentLedger $ledger,
        private AuthorityChangeGuard $authority,
        private SupportTicketLedger $tickets = new SupportTicketLedger,
    ) {}

    public function create(
        CanonicalIdentifier $attachment,
        string $attachmentReference,
        CanonicalIdentifier $ticket,
        string $filename,
        string $declaredContentType,
        int $byteSize,
        ?string $storageReference,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
        ?string $contentDigest = null,
    ): void {
        DB::transaction(function () use (
            $attachment, $attachmentReference, $ticket, $filename, $declaredContentType,
            $byteSize, $storageReference, $idempotencyKey, $actor, $reason, $contentDigest,
        ): void {
            SecurityChangeFence::acquire();
            $ticketSnapshot = $this->tickets->snapshot($ticket);
            $this->authority->verify('support_attachments.create', $actor, $ticketSnapshot, [
                'record_family' => 'support', 'record_type' => 'support_attachment',
                'record_id' => $attachment->value, 'ticket_id' => $ticket->value,
                'attachment_reference' => $attachmentReference,
                'state' => SupportAttachmentState::PendingValidation->value, 'revision' => 1,
            ], $reason);
            $this->ledger->materializePendingValidation(
                $attachment, $attachmentReference, $ticket, $filename, $declaredContentType,
                $byteSize, $storageReference, $idempotencyKey, $actor, $reason, $contentDigest,
            );
        }, 3);
    }

    public function transition(
        CanonicalIdentifier $attachment,
        int $expectedRevision,
        SupportAttachmentState $next,
        ?string $contentDigest,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        return DB::transaction(function () use (
            $attachment, $expectedRevision, $next, $contentDigest, $actor, $reason,
        ): int {
            SecurityChangeFence::acquire();
            $before = $this->ledger->snapshot($attachment);
            if (($before['revision'] ?? null) !== $expectedRevision) {
                throw new InvalidArgumentException('Support attachment is unavailable or stale.');
            }
            $this->authority->verify('support_attachments.transition', $actor, $before, [
                ...$before, 'record_family' => 'support', 'record_type' => 'support_attachment',
                'state' => $next->value, 'revision' => $expectedRevision + 1,
            ], $reason);

            return $this->ledger->transition($attachment, $expectedRevision, $next, $contentDigest, $actor, $reason);
        }, 3);
    }
}
