<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;

/** Applies central authority before a restricted complaint review binding is created or read. */
final readonly class AuthorizedSupportComplaintReviewOperations
{
    public function __construct(
        private SupportComplaintReviewLedger $ledger,
        private SupportTicketLedger $tickets,
        private AuthorityChangeGuard $authority,
    ) {}

    public function create(
        CanonicalIdentifier $review,
        CanonicalIdentifier $ticket,
        string $complaintReference,
        string $complaintKind,
        string $restrictedQueueReference,
        string $reviewerReference,
        string $accusedActorReference,
        string $conflictFenceReference,
        string $disclosureScopeReference,
        string $reviewPurpose,
        string $independentAuthorityReference,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        return DB::transaction(function () use (
            $review, $ticket, $complaintReference, $complaintKind, $restrictedQueueReference,
            $reviewerReference, $accusedActorReference, $conflictFenceReference, $disclosureScopeReference,
            $reviewPurpose, $independentAuthorityReference, $idempotencyKey, $actor, $reason,
        ): CanonicalIdentifier {
            SecurityChangeFence::acquire();
            $before = $this->tickets->snapshot($ticket);
            $this->authority->verify('support_complaint_reviews.create', $actor, $before, [
                ...$before, 'record_family' => 'support', 'record_type' => 'support_complaint_review',
                'record_id' => $review->value, 'ticket_id' => $ticket->value,
                'complaint_reference' => $complaintReference, 'complaint_kind' => $complaintKind,
                'restricted_queue_reference' => $restrictedQueueReference,
                'reviewer_reference' => $reviewerReference, 'accused_actor_reference' => $accusedActorReference,
                'conflict_fence_reference' => $conflictFenceReference,
                'disclosure_scope_reference' => $disclosureScopeReference,
                'review_purpose' => $reviewPurpose,
                'independent_authority_reference' => $independentAuthorityReference,
            ], $reason);

            return $this->ledger->create(
                $review, $ticket, $complaintReference, $complaintKind, $restrictedQueueReference,
                $reviewerReference, $accusedActorReference, $conflictFenceReference,
                $disclosureScopeReference, $reviewPurpose, $independentAuthorityReference,
                $idempotencyKey, $actor, $reason,
            );
        });
    }

    /** @return array<string,string> */
    public function snapshot(CanonicalIdentifier $review, CanonicalIdentifier $actor, string $reason): array
    {
        return DB::transaction(function () use ($review, $actor, $reason): array {
            SecurityChangeFence::acquire();
            $before = $this->ledger->snapshot($review);
            $this->authority->verify('support_complaint_reviews.read', $actor, $before, $before, $reason);

            return $before;
        });
    }
}
