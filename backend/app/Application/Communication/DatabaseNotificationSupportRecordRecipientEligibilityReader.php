<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Resolves current Support ticket participants through the owning membership authority. */
final readonly class DatabaseNotificationSupportRecordRecipientEligibilityReader implements NotificationRecordRecipientEligibilityReader
{
    public function __construct(private SupportParticipantNotificationMembershipReader $membership) {}

    public function eligibleForRecord(
        string $recordReference,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): array {
        if ($context !== 'support.ticket') {
            throw new \InvalidArgumentException('Support record recipient authority is unavailable.');
        }
        if ($recordReference !== $contextReference || $eventTimeBasis !== 'current_authorized'
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            return [];
        }
        try {
            $ticket = CanonicalIdentifier::fromString($recordReference);
        } catch (\InvalidArgumentException) {
            return [];
        }

        // Participant grant/revocation and current membership facts use the same
        // transaction fence. Acquire it before selecting candidates so a revoke
        // cannot commit between the active-participant query and membership reads.
        SecurityChangeFence::acquire();
        $rows = DB::table('support_ticket_participants')->where('ticket_id', $ticket->value)
            ->where('purpose', $purpose)->whereNull('revoked_at')->orderBy('participant_reference')
            ->orderBy('id')->get([
                'id', 'participant_reference', 'participant_role', 'scope_reference', 'purpose',
                'membership_evidence_reference', 'revision',
            ]);
        $eligible = [];
        foreach ($rows as $row) {
            $participant = DatabaseRow::string($row, 'participant_reference');
            $role = DatabaseRow::string($row, 'participant_role');
            $scope = DatabaseRow::string($row, 'scope_reference');
            $rowPurpose = DatabaseRow::string($row, 'purpose');
            $recordedMembership = DatabaseRow::nullableString($row, 'membership_evidence_reference');
            if ($recordedMembership === null) {
                continue;
            }
            try {
                $membership = $this->membership->currentMembership($ticket, $participant, $role, $scope, $rowPurpose);
            } catch (\InvalidArgumentException) {
                continue;
            }
            if ($membership === null || ! $membership->matches($ticket, $participant, $role, $scope, $purpose)) {
                continue;
            }
            $evidence = 'notification-support-record.sha256:'.hash('sha256', implode("\0", [
                DatabaseRow::string($row, 'id'), (string) DatabaseRow::integer($row, 'revision'),
                $ticket->value, $participant, $role, $scope, $purpose,
                $recordedMembership, $membership->membershipEvidenceReference,
            ]));
            $candidate = new NotificationRecipientCandidate($participant, $context, $ticket->value, $evidence);
            $eligible[] = new NotificationRecordRecipientEligibilityEvidence(
                $candidate, $ticket->value, $context, $ticket->value, $evidence,
            );
        }

        return $eligible;
    }
}
