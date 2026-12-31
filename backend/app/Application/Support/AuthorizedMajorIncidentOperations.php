<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Execution\ExecutionOutcome;
use App\Application\Execution\ExecutionTransaction;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Applies central authority and exact incident binding before incident mutation. */
final readonly class AuthorizedMajorIncidentOperations
{
    public function __construct(
        private MajorIncidentLedger $ledger,
        private AuthorityChangeGuard $authority,
        private ExecutionTransaction $execution,
    ) {}

    public function create(
        CanonicalIdentifier $incident,
        string $incidentReference,
        string $affectedScopeReference,
        string $severity,
        string $summary,
        string $sanitizedUpdate,
        CanonicalIdentifier $coordinator,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): void {
        $fingerprint = hash('sha256', json_encode([
            'incident' => $incident->value,
            'reference' => $incidentReference,
            'scope' => $affectedScopeReference,
            'severity' => $severity,
            'summary' => $summary,
            'update' => $sanitizedUpdate,
            'coordinator' => $coordinator->value,
            'actor' => $actor->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
        $this->execution->execute(
            'support', 'support.major_incident.create', $incident->value, $idempotencyKey,
            $fingerprint, $actor->value,
            function (string $attempt) use (
                $incident, $incidentReference, $affectedScopeReference, $severity, $summary,
                $sanitizedUpdate, $coordinator, $idempotencyKey, $actor, $reason,
            ): ExecutionOutcome {
                $this->authority->verify('support_major_incidents.create', $actor, [], [
                    'record_family' => 'support', 'record_type' => 'major_incident', 'record_id' => $incident->value,
                    'incident_reference' => $incidentReference, 'affected_scope_reference' => $affectedScopeReference,
                    'severity' => $severity, 'state' => MajorIncidentState::Reported->value, 'revision' => 1,
                ], $reason);
                $this->ledger->materializeReported(
                    $incident, $incidentReference, $affectedScopeReference, $severity, $summary,
                    $sanitizedUpdate, $coordinator, $idempotencyKey, $actor, $reason,
                );
                SupportNotificationExecutionContracts::record($this->execution, $attempt, SupportNotificationExecutionContracts::MAJOR_INCIDENT_UPDATED, [
                        'incident_reference' => $incidentReference,
                        'severity' => $severity,
                        'state' => MajorIncidentState::Reported->value,
                        'affected_scope_reference' => $affectedScopeReference,
                        'sanitized_update' => $sanitizedUpdate,
                    ]);

                return new ExecutionOutcome('created:'.$incident->value, ['outcome' => 'reported']);
            },
        );
    }

    public function transition(
        CanonicalIdentifier $incident,
        int $expectedRevision,
        MajorIncidentState $next,
        string $sanitizedUpdate,
        string $evidenceReference,
        CanonicalIdentifier $actor,
        string $reason,
    ): int {
        $idempotencyKey = 'support-major-incident-transition:'.$incident->value.':'.$expectedRevision;
        $fingerprint = hash('sha256', json_encode([
            'incident' => $incident->value,
            'revision' => $expectedRevision,
            'next' => $next->value,
            'update' => $sanitizedUpdate,
            'evidence' => $evidenceReference,
            'actor' => $actor->value,
            'reason' => $reason,
        ], JSON_THROW_ON_ERROR));
        $outcome = $this->execution->execute(
            'support', 'support.major_incident.transition', $incident->value, $idempotencyKey,
            $fingerprint, $actor->value,
            function (string $attempt) use (
                $incident, $expectedRevision, $next, $sanitizedUpdate, $evidenceReference, $actor, $reason,
            ): ExecutionOutcome {
                $before = $this->ledger->snapshot($incident);
                if (($before['revision'] ?? null) !== $expectedRevision) {
                    throw new InvalidArgumentException('Support incident is unavailable or stale.');
                }
                $this->authority->verify('support_major_incidents.transition', $actor, $before, [
                    ...$before, 'state' => $next->value, 'revision' => $expectedRevision + 1,
                    'evidence_reference' => $evidenceReference,
                ], $reason);

                $revision = $this->ledger->transition(
                    $incident, $expectedRevision, $next, $sanitizedUpdate, $evidenceReference, $actor, $reason,
                );
                SupportNotificationExecutionContracts::record($this->execution, $attempt, SupportNotificationExecutionContracts::MAJOR_INCIDENT_UPDATED, [
                        'incident_reference' => $before['incident_reference'],
                        'severity' => $before['severity'],
                        'state' => $next->value,
                        'affected_scope_reference' => $before['affected_scope_reference'],
                        'sanitized_update' => $sanitizedUpdate,
                    ]);

                return new ExecutionOutcome('revision:'.$revision, ['outcome' => 'transitioned', 'revision' => $revision]);
            },
        );

        if (preg_match('/^revision:([1-9][0-9]*)$/D', $outcome, $matches) !== 1) {
            throw new InvalidArgumentException('Support incident outcome is unavailable.');
        }

        return (int) $matches[1];
    }
}
