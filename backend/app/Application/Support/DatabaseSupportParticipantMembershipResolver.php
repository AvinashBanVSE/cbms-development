<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Communication\DatabaseNotificationSpecificUserEligibilityReader;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Resolves provider-agent participation only from the current ticket assignment and provider account binding. */
final readonly class DatabaseSupportParticipantMembershipResolver implements SupportParticipantMembershipResolver
{
    private NotificationSpecificUserEligibilityReader $accounts;

    public function __construct(?NotificationSpecificUserEligibilityReader $accounts = null)
    {
        $this->accounts = $accounts ?? new DatabaseNotificationSpecificUserEligibilityReader;
    }

    public function resolve(CanonicalIdentifier $ticket, string $participantReference, string $participantRole,
        string $scopeReference, string $purpose): SupportParticipantMembershipEvidence
    {
        if ($participantRole !== 'provider_agent'
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        try {
            $account = CanonicalIdentifier::fromString($participantReference);
            $provider = CanonicalIdentifier::fromString($scopeReference);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }

        $ticketRow = DB::table('support_tickets')->where('id', $ticket->value)
            ->lockForUpdate()->first(['current_provider_reference', 'revision']);
        if ($ticketRow === null
            || DatabaseRow::string($ticketRow, 'current_provider_reference') !== $provider->value) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $responsibility = DB::table('support_ticket_responsibilities')
            ->where('ticket_id', $ticket->value)->where('agent_reference', $account->value)
            ->whereNull('ended_at')->lockForUpdate()->first(['id', 'assignment_reference', 'started_at']);
        if ($responsibility === null) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $accountEvidence = $this->accounts->eligibleCandidate(
            $account->value, 'provider', $provider->value, $purpose, 'current_authorized', null,
        );
        if ($accountEvidence === null || $accountEvidence->reference !== $account->value
            || $accountEvidence->context !== 'provider' || $accountEvidence->contextReference !== $provider->value) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $evidenceReference = 'support-membership.sha256:'.hash('sha256', implode("\0", [
            $ticket->value,
            (string) DatabaseRow::integer($ticketRow, 'revision'),
            $account->value,
            'provider_agent',
            $provider->value,
            $purpose,
            DatabaseRow::string($responsibility, 'id'),
            DatabaseRow::string($responsibility, 'assignment_reference'),
            DatabaseRow::string($responsibility, 'started_at'),
            $accountEvidence->eligibilityEvidenceReference,
        ]));

        return new SupportParticipantMembershipEvidence(
            $ticket, $account->value, 'provider_agent', $provider->value, $purpose, $evidenceReference,
        );
    }
}
