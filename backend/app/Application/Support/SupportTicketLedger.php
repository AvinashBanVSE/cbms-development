<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;

/** Persists exact support-ticket context and lifecycle; it grants no authority and does not expose a route. */
final readonly class SupportTicketLedger
{
    public function __construct(private SupportTicketLifecycle $lifecycle = new SupportTicketLifecycle) {}

    public function materializeSubmitted(
        CanonicalIdentifier $ticket,
        string $ticketReference,
        string $ticketType,
        string $subject,
        string $description,
        string $requesterReference,
        string $accountContextReference,
        string $scopeReference,
        string $affectedEntityReference,
        string $originalProviderReference,
        string $currentProviderReference,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
        ?SupportTicketImpact $reportedImpact = null,
        ?SupportTicketUrgency $reportedUrgency = null,
        ?int $providerRelationshipVersion = null,
        ?string $requesterEligibilityEvidenceReference = null,
        SupportTicketContext $ticketContext = SupportTicketContext::Customer,
    ): void {
        $this->requireTransaction();
        $this->requireReference($ticketReference, 80, 'Support ticket reference is unavailable.');
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{2,79}$/D', $ticketReference) !== 1) {
            throw new InvalidArgumentException('Support ticket reference is unavailable.');
        }
        if (! in_array($ticketType, ['incident', 'service_request', 'question', 'complaint', 'feature_request', 'security_incident'], true)
            || $subject === '' || trim($subject) !== $subject || str_contains($subject, "\0")
            || $description === '' || trim($description) !== $description || str_contains($description, "\0")) {
            throw new InvalidArgumentException('Support ticket content is unavailable.');
        }
        foreach ([$requesterReference, $accountContextReference, $scopeReference, $affectedEntityReference,
            $originalProviderReference, $currentProviderReference] as $reference) {
            $this->requireReference($reference, 150, 'Support ticket context binding is unavailable.');
        }
        $this->requireIdempotencyKey($idempotencyKey);
        $this->requireReason($reason);
        if ($providerRelationshipVersion !== null && $providerRelationshipVersion < 1) {
            throw new InvalidArgumentException('Support ticket provider relationship version is unavailable.');
        }
        if ($requesterEligibilityEvidenceReference !== null) {
            $this->requireReference($requesterEligibilityEvidenceReference, 150,
                'Support ticket requester eligibility evidence is unavailable.');
        }

        $existing = DB::table('support_tickets')->where('idempotency_key', $idempotencyKey)
            ->lockForUpdate()->first();
        if ($existing !== null) {
            if (! $this->sameTicket($existing, $ticket, $ticketReference, $ticketType, $subject, $description,
                $requesterReference, $accountContextReference, $scopeReference, $affectedEntityReference,
                $originalProviderReference, $currentProviderReference, $reportedImpact, $reportedUrgency,
                $providerRelationshipVersion, $requesterEligibilityEvidenceReference, $ticketContext)) {
                throw new InvalidArgumentException('Support ticket idempotency binding conflicts.');
            }

            return;
        }
        if (DB::table('support_tickets')->where('id', $ticket->value)->exists()
            || DB::table('support_tickets')->where('ticket_reference', $ticketReference)->exists()) {
            throw new InvalidArgumentException('Support ticket identity already exists.');
        }
        $now = now();
        DB::table('support_tickets')->insert([
            'id' => $ticket->value, 'ticket_reference' => $ticketReference, 'ticket_type' => $ticketType,
            'subject' => $subject, 'description' => $description,
            'requester_reference' => $requesterReference, 'account_context_reference' => $accountContextReference,
            'support_context_kind' => $ticketContext->value,
            'scope_reference' => $scopeReference, 'affected_entity_reference' => $affectedEntityReference,
            'original_provider_reference' => $originalProviderReference,
            'current_provider_reference' => $currentProviderReference,
            'provider_relationship_version' => $providerRelationshipVersion,
            'requester_eligibility_evidence_reference' => $requesterEligibilityEvidenceReference,
            'impact' => $reportedImpact?->value, 'urgency' => $reportedUrgency?->value,
            'priority' => SupportTicketPriority::P3->value,
            'state' => SupportTicketState::Submitted->value, 'revision' => 1,
            'idempotency_key' => $idempotencyKey, 'actor_reference' => $actor->value,
            'reason' => $reason, 'created_at' => $now, 'updated_at' => $now,
        ]);
        $this->history($ticket->value, 1, null, SupportTicketState::Submitted->value, $actor, $reason,
            $this->historySnapshot($ticket->value, $ticketReference, $ticketType, $requesterReference,
                $accountContextReference, $scopeReference, $affectedEntityReference,
                $ticketContext->value,
                $originalProviderReference, $currentProviderReference, $reportedImpact?->value,
                $reportedUrgency?->value, SupportTicketPriority::P3->value,
                SupportTicketState::Submitted->value, 1, null, $providerRelationshipVersion,
                $requesterEligibilityEvidenceReference));
    }

    public function transition(
        CanonicalIdentifier $ticket,
        int $expectedRevision,
        SupportTicketState $next,
        CanonicalIdentifier $actor,
        string $reason,
        ?string $customerWaitAction = null,
    ): int {
        $this->requireTransaction();
        $this->requireReason($reason);
        if ($next === SupportTicketState::AwaitingCustomer) {
            $this->requireCustomerWaitAction($customerWaitAction);
        } elseif ($customerWaitAction !== null) {
            throw new InvalidArgumentException('Support customer wait action is unavailable for this transition.');
        }
        $row = DB::table('support_tickets')->where('id', $ticket->value)->lockForUpdate()->first();
        if ($row === null || DatabaseRow::integer($row, 'revision') !== $expectedRevision) {
            throw new InvalidArgumentException('Support ticket is unavailable or stale.');
        }
        $current = SupportTicketState::tryFrom(DatabaseRow::string($row, 'state'));
        if ($current === null) {
            throw new InvalidArgumentException('Support ticket transition is unavailable.');
        }
        $next = $this->lifecycle->transition($current, $next);
        $revision = $expectedRevision + 1;
        $rowId = DatabaseRow::string($row, 'id');
        $this->history($rowId, $revision, $current->value, $next->value, $actor, $reason,
            $this->historySnapshot($rowId, DatabaseRow::string($row, 'ticket_reference'), DatabaseRow::string($row, 'ticket_type'),
                DatabaseRow::string($row, 'requester_reference'), DatabaseRow::string($row, 'account_context_reference'),
                DatabaseRow::string($row, 'scope_reference'), DatabaseRow::string($row, 'affected_entity_reference'),
                DatabaseRow::string($row, 'support_context_kind'),
                DatabaseRow::string($row, 'original_provider_reference'), DatabaseRow::string($row, 'current_provider_reference'),
                $this->nullableString($row, 'impact'), $this->nullableString($row, 'urgency'),
                DatabaseRow::string($row, 'priority'),
                $next->value, $revision, $next === SupportTicketState::AwaitingCustomer ? $customerWaitAction : null,
                DatabaseRow::nullableInteger($row, 'provider_relationship_version'),
                $this->nullableString($row, 'requester_eligibility_evidence_reference')));
        DB::table('support_tickets')->where('id', $rowId)->update([
            'state' => $next->value, 'revision' => $revision,
            'customer_wait_action' => $next === SupportTicketState::AwaitingCustomer ? $customerWaitAction : null,
            'actor_reference' => $actor->value, 'reason' => $reason, 'updated_at' => now(),
        ]);

        return $revision;
    }

    public function assessTriage(
        CanonicalIdentifier $ticket,
        int $expectedRevision,
        SupportTicketTriageAssessment $assessment,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $this->requireTransaction();
        $this->requireReason($reason);
        $row = DB::table('support_tickets')->where('id', $ticket->value)->lockForUpdate()->first();
        if ($row === null || DatabaseRow::integer($row, 'revision') !== $expectedRevision) {
            throw new InvalidArgumentException('Support ticket is unavailable or stale.');
        }
        $state = SupportTicketState::tryFrom(DatabaseRow::string($row, 'state'));
        if ($state === null || $state->isTerminal()) {
            throw new InvalidArgumentException('Support ticket triage is unavailable.');
        }
        $revision = $expectedRevision + 1;
        $id = DatabaseRow::string($row, 'id');
        $this->history($id, $revision, $state->value, $state->value, $actor, $reason,
            $this->historySnapshot($id, DatabaseRow::string($row, 'ticket_reference'),
                DatabaseRow::string($row, 'ticket_type'), DatabaseRow::string($row, 'requester_reference'),
                DatabaseRow::string($row, 'account_context_reference'), DatabaseRow::string($row, 'scope_reference'),
                DatabaseRow::string($row, 'affected_entity_reference'),
                DatabaseRow::string($row, 'support_context_kind'),
                DatabaseRow::string($row, 'original_provider_reference'),
                DatabaseRow::string($row, 'current_provider_reference'), $assessment->impact->value,
                $assessment->urgency->value, $assessment->priority->value, $state->value, $revision,
                $this->nullableString($row, 'customer_wait_action'),
                DatabaseRow::nullableInteger($row, 'provider_relationship_version'),
                $this->nullableString($row, 'requester_eligibility_evidence_reference')));
        DB::table('support_tickets')->where('id', $id)->update([
            'impact' => $assessment->impact->value, 'urgency' => $assessment->urgency->value,
            'priority' => $assessment->priority->value, 'triaged_at' => now('UTC'), 'revision' => $revision,
            'actor_reference' => $actor->value, 'reason' => $reason, 'updated_at' => now(),
        ]);

        return $revision;
    }

    /** @return array<string,string|int|null> */
    public function snapshot(CanonicalIdentifier $ticket): array
    {
        $this->requireTransaction();
        $row = DB::table('support_tickets')->where('id', $ticket->value)->lockForUpdate()->first();
        if ($row === null) {
            throw new InvalidArgumentException('Support ticket is unavailable.');
        }

        return [
            'record_family' => 'support', 'record_type' => 'support_ticket',
            'record_id' => DatabaseRow::string($row, 'id'), 'ticket_reference' => DatabaseRow::string($row, 'ticket_reference'),
            'ticket_type' => DatabaseRow::string($row, 'ticket_type'), 'requester_reference' => DatabaseRow::string($row, 'requester_reference'),
            'support_context_kind' => DatabaseRow::string($row, 'support_context_kind'),
            'account_context_reference' => DatabaseRow::string($row, 'account_context_reference'),
            'scope_reference' => DatabaseRow::string($row, 'scope_reference'),
            'affected_entity_reference' => DatabaseRow::string($row, 'affected_entity_reference'),
            'original_provider_reference' => DatabaseRow::string($row, 'original_provider_reference'),
            'current_provider_reference' => DatabaseRow::string($row, 'current_provider_reference'),
            'provider_relationship_version' => DatabaseRow::nullableInteger($row, 'provider_relationship_version'),
            'requester_eligibility_evidence_reference' => $this->nullableString($row, 'requester_eligibility_evidence_reference'),
            'impact' => $this->nullableString($row, 'impact'), 'urgency' => $this->nullableString($row, 'urgency'),
            'triaged_at' => $this->nullableString($row, 'triaged_at'),
            'customer_wait_action' => $this->nullableString($row, 'customer_wait_action'),
            'priority' => DatabaseRow::string($row, 'priority'),
            'state' => DatabaseRow::string($row, 'state'), 'revision' => DatabaseRow::integer($row, 'revision'),
        ];
    }

    private function sameTicket(
        object $row,
        CanonicalIdentifier $ticket,
        string $ticketReference,
        string $ticketType,
        string $subject,
        string $description,
        string $requesterReference,
        string $accountContextReference,
        string $scopeReference,
        string $affectedEntityReference,
        string $originalProviderReference,
        string $currentProviderReference,
        ?SupportTicketImpact $reportedImpact,
        ?SupportTicketUrgency $reportedUrgency,
        ?int $providerRelationshipVersion,
        ?string $requesterEligibilityEvidenceReference,
        SupportTicketContext $ticketContext,
    ): bool {
        return DatabaseRow::string($row, 'id') === $ticket->value
            && DatabaseRow::string($row, 'ticket_reference') === $ticketReference
            && DatabaseRow::string($row, 'ticket_type') === $ticketType
            && DatabaseRow::string($row, 'subject') === $subject
            && DatabaseRow::string($row, 'description') === $description
            && DatabaseRow::string($row, 'requester_reference') === $requesterReference
            && DatabaseRow::string($row, 'account_context_reference') === $accountContextReference
            && DatabaseRow::string($row, 'support_context_kind') === $ticketContext->value
            && DatabaseRow::string($row, 'scope_reference') === $scopeReference
            && DatabaseRow::string($row, 'affected_entity_reference') === $affectedEntityReference
            && DatabaseRow::string($row, 'original_provider_reference') === $originalProviderReference
            && DatabaseRow::string($row, 'current_provider_reference') === $currentProviderReference
            && DatabaseRow::nullableInteger($row, 'provider_relationship_version') === $providerRelationshipVersion
            && $this->nullableString($row, 'requester_eligibility_evidence_reference')
                === $requesterEligibilityEvidenceReference
            && $this->initialReportedTriageMatches(
                DatabaseRow::string($row, 'id'), $reportedImpact?->value, $reportedUrgency?->value,
            );
    }

    private function initialReportedTriageMatches(string $ticket, ?string $impact, ?string $urgency): bool
    {
        $snapshot = DB::table('support_ticket_history')->where('ticket_id', $ticket)
            ->where('revision', 1)->value('snapshot');
        if (! is_string($snapshot)) {
            return false;
        }
        try {
            $initial = json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }
        if (! is_array($initial)) {
            return false;
        }

        return array_key_exists('impact', $initial) && array_key_exists('urgency', $initial)
            && $initial['impact'] === $impact && $initial['urgency'] === $urgency;
    }

    /** @return array<string,string|int|null> */
    private function historySnapshot(
        string $id,
        string $reference,
        string $type,
        string $requester,
        string $account,
        string $scope,
        string $entity,
        string $ticketContext,
        string $originalProvider,
        string $currentProvider,
        ?string $impact,
        ?string $urgency,
        string $priority,
        string $state,
        int $revision,
        ?string $customerWaitAction = null,
        ?int $providerRelationshipVersion = null,
        ?string $requesterEligibilityEvidenceReference = null,
    ): array {
        return [
            'id' => $id, 'ticket_reference' => $reference, 'ticket_type' => $type,
            'requester_reference' => $requester, 'account_context_reference' => $account,
            'support_context_kind' => $ticketContext,
            'scope_reference' => $scope, 'affected_entity_reference' => $entity,
            'original_provider_reference' => $originalProvider,
            'current_provider_reference' => $currentProvider,
            'provider_relationship_version' => $providerRelationshipVersion,
            'requester_eligibility_evidence_reference' => $requesterEligibilityEvidenceReference,
            'impact' => $impact, 'urgency' => $urgency,
            'priority' => $priority, 'state' => $state, 'revision' => $revision,
            'customer_wait_action' => $customerWaitAction,
        ];
    }

    private function requireCustomerWaitAction(?string $action): void
    {
        if ($action === null || $action === '' || trim($action) !== $action || mb_strlen($action) > 500
            || preg_match('/[\r\n\x00]/', $action) === 1) {
            throw new InvalidArgumentException('A specific Support customer action is required.');
        }
    }

    private function nullableString(object $row, string $column): ?string
    {
        $value = $row->{$column} ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException('Support ticket triage data is unavailable.');
        }

        return $value;
    }

    /** @param array<string,string|int|null> $snapshot */
    private function history(string $ticket, int $revision, ?string $from, string $to,
        CanonicalIdentifier $actor, string $reason, array $snapshot): void
    {
        try {
            $json = json_encode($snapshot, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Support ticket history is unavailable.', previous: $exception);
        }
        DB::table('support_ticket_history')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket,
            'revision' => $revision, 'from_state' => $from, 'to_state' => $to,
            'actor_reference' => $actor->value, 'reason' => $reason,
            'snapshot' => $json, 'recorded_at' => DB::raw('clock_timestamp()'),
        ]);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Support ticket work requires its owning transaction.');
        }
    }

    private function requireReference(string $value, int $max, string $message): void
    {
        if ($value === '' || trim($value) !== $value || mb_strlen($value) > $max
            || preg_match('/[\r\n\x00]/', $value)) {
            throw new InvalidArgumentException($message);
        }
    }

    private function requireIdempotencyKey(string $value): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{0,199}$/D', $value) !== 1) {
            throw new InvalidArgumentException('Support ticket idempotency key is unavailable.');
        }
    }

    private function requireReason(string $reason): void
    {
        if ($reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support ticket operation reason is invalid.');
        }
    }
}
