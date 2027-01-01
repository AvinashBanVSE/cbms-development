<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Communication\DatabaseNotificationSpecificUserEligibilityReader;
use App\Application\Communication\NotificationSpecificUserEligibilityReader;
use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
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
        if (! in_array($participantRole, ['customer', 'provider_agent'], true)
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        try {
            $account = CanonicalIdentifier::fromString($participantReference);
            $scope = CanonicalIdentifier::fromString($scopeReference);
        } catch (InvalidArgumentException) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }

        // Serialize membership reads with account, context and responsibility changes.
        SecurityChangeFence::acquire();
        $ticketRow = DB::table('support_tickets')->where('id', $ticket->value)
            ->lockForUpdate()->first([
                'current_provider_reference', 'account_context_reference', 'scope_reference',
                'affected_entity_reference', 'revision',
            ]);
        if ($ticketRow === null) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }

        if ($participantRole === 'customer') {
            return $this->resolveCustomer($ticket, $account, $scope, $scopeReference, $purpose, $ticketRow);
        }

        if (DatabaseRow::string($ticketRow, 'current_provider_reference') !== $scope->value) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $responsibility = DB::table('support_ticket_responsibilities')
            ->where('ticket_id', $ticket->value)->where('agent_reference', $account->value)
            ->whereNull('ended_at')->lockForUpdate()->first(['id', 'assignment_reference', 'started_at']);
        if ($responsibility === null) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $accountEvidence = $this->accounts->eligibleCandidate(
            $account->value, 'provider', $scope->value, $purpose, 'current_authorized', null,
        );
        if ($accountEvidence === null || $accountEvidence->reference !== $account->value
            || $accountEvidence->context !== 'provider' || $accountEvidence->contextReference !== $scope->value) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $evidenceReference = 'support-membership.sha256:'.hash('sha256', implode("\0", [
            $ticket->value,
            (string) DatabaseRow::integer($ticketRow, 'revision'),
            $account->value,
            'provider_agent',
            $scope->value,
            $purpose,
            DatabaseRow::string($responsibility, 'id'),
            DatabaseRow::string($responsibility, 'assignment_reference'),
            DatabaseRow::string($responsibility, 'started_at'),
            $accountEvidence->eligibilityEvidenceReference,
        ]));

        return new SupportParticipantMembershipEvidence(
            $ticket, $account->value, 'provider_agent', $scope->value, $purpose, $evidenceReference,
        );
    }

    /** @param object{current_provider_reference:string,scope_reference:string,revision:int|string} $ticketRow */
    private function resolveCustomer(CanonicalIdentifier $ticket, CanonicalIdentifier $account, CanonicalIdentifier $scope,
        string $scopeReference, string $purpose, object $ticketRow): SupportParticipantMembershipEvidence
    {
        if (DatabaseRow::string($ticketRow, 'scope_reference') !== $scope->value) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        if (DatabaseRow::string($ticketRow, 'affected_entity_reference') !== $scope->value) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $entity = DB::table('business_entities')->where('id', $scope->value)
            ->where('state', 'Active')->sharedLock()->first(['kind', 'parent_organization_id']);
        if ($entity === null) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $entityKind = DatabaseRow::string($entity, 'kind');
        $context = match ($entityKind) {
            'organization' => 'organization',
            'distributor', 'shop' => 'unit',
            default => throw new InvalidArgumentException('Support participant membership evidence is unavailable.'),
        };
        $accountContext = $context === 'organization'
            ? $scope->value
            : DatabaseRow::nullableString($entity, 'parent_organization_id');
        if (! is_string($accountContext)
            || DatabaseRow::string($ticketRow, 'account_context_reference') !== $accountContext) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $accountEvidence = $this->accounts->eligibleCandidate(
            $account->value, $context, $scope->value, $purpose, 'current_authorized', null,
        );
        if ($accountEvidence === null || $accountEvidence->reference !== $account->value
            || $accountEvidence->context !== $context || $accountEvidence->contextReference !== $scope->value) {
            throw new InvalidArgumentException('Support participant membership evidence is unavailable.');
        }
        $evidenceReference = 'support-membership.sha256:'.hash('sha256', implode("\0", [
            $ticket->value,
            (string) DatabaseRow::integer($ticketRow, 'revision'),
            $account->value,
            'customer',
            $scope->value,
            $entityKind,
            $purpose,
            $accountEvidence->eligibilityEvidenceReference,
        ]));

        return new SupportParticipantMembershipEvidence(
            $ticket, $account->value, 'customer', $scopeReference, $purpose, $evidenceReference,
        );
    }
}
