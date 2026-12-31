<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Execution\EventRegistry;
use App\Application\Execution\ExecutionTransaction;
use InvalidArgumentException;

/** Exact durable-outbox payload contracts for source-owned Support events. */
final class SupportNotificationExecutionContracts
{
    public const TICKET_SUBMITTED = 'support.ticket.submitted';

    public const TICKET_AWAITING_CUSTOMER = 'support.ticket.awaiting_customer';

    public const TICKET_RESOLVED = 'support.ticket.resolved';

    public const TICKET_REOPENED = 'support.ticket.reopened';

    public const TICKET_CLOSED = 'support.ticket.closed';

    public const TICKET_CANCELLED = 'support.ticket.cancelled';

    public const TICKET_REJECTED = 'support.ticket.rejected';

    public const TICKET_CUSTOMER_REPLY = 'support.ticket.customer_reply';

    public const TICKET_AGENT_REPLY = 'support.ticket.agent_reply';

    public const TICKET_ASSIGNMENT_CHANGED = 'support.ticket.assignment.changed';

    public const TICKET_ESCALATION = 'support.ticket.escalation';

    public const TICKET_REQUEST_DECISION = 'support.ticket.request_decision';

    public const MAJOR_INCIDENT_UPDATED = 'support.major_incident.updated';

    /** @param array<string,mixed> $payload */
    public static function record(
        ExecutionTransaction $execution,
        string $attempt,
        string $event,
        array $payload,
    ): void {
        self::assertPayload($event, $payload);
        $execution->recordEvent($attempt, $event, 'support', $payload);
    }

    /** @param array<string,mixed> $payload */
    public static function assertPayload(string $event, array $payload): void
    {
        $scope = ['ticket_reference' => 'non_empty_string', 'support_scope_reference' => 'non_empty_string'];
        $contract = match ($event) {
            self::TICKET_SUBMITTED => $scope + ['state' => [SupportTicketState::Submitted->value]],
            self::TICKET_AWAITING_CUSTOMER => $scope + ['state' => [SupportTicketState::AwaitingCustomer->value]],
            self::TICKET_RESOLVED => $scope + ['state' => [SupportTicketState::Resolved->value]],
            self::TICKET_REOPENED => $scope + ['state' => [SupportTicketState::InProgress->value]],
            self::TICKET_CLOSED => $scope + [
                'state' => [SupportTicketState::Closed->value], 'close_revision' => 'positive_integer',
            ],
            self::TICKET_CANCELLED => $scope + [
                'state' => [SupportTicketState::Cancelled->value], 'close_revision' => 'positive_integer',
            ],
            self::TICKET_REJECTED => $scope + [
                'state' => [SupportTicketState::Rejected->value], 'rejection_revision' => 'positive_integer',
            ],
            self::TICKET_CUSTOMER_REPLY, self::TICKET_AGENT_REPLY => $scope + [
                'message_reference' => 'non_empty_string', 'conversation_revision' => 'positive_integer',
            ],
            self::TICKET_ASSIGNMENT_CHANGED => $scope + ['assignment_reference' => 'non_empty_string'],
            self::TICKET_ESCALATION => $scope + [
                'escalation_reference' => 'non_empty_string',
                'state' => array_column(SupportEscalationState::cases(), 'value'),
            ],
            self::TICKET_REQUEST_DECISION => $scope + [
                'request_reference' => 'non_empty_string',
                'decision' => [
                    InternalAssistanceRequestState::Accepted->value,
                    InternalAssistanceRequestState::Rejected->value,
                ],
            ],
            self::MAJOR_INCIDENT_UPDATED => [
                'incident_reference' => 'non_empty_string',
                'severity' => ['P1', 'P2', 'P3', 'P4'],
                'state' => array_column(MajorIncidentState::cases(), 'value'),
                'affected_scope_reference' => 'non_empty_string',
                'sanitized_update' => 'non_empty_string',
            ],
            default => throw new InvalidArgumentException('Support notification event is unavailable.'),
        };
        $actual = array_keys($payload);
        $expected = array_keys($contract);
        sort($actual);
        sort($expected);
        if ($actual !== $expected) {
            throw new InvalidArgumentException('Support notification event payload is unavailable.');
        }
        foreach ($contract as $field => $rule) {
            $value = $payload[$field];
            $valid = match (true) {
                $rule === 'non_empty_string' => is_string($value) && $value !== '' && trim($value) === $value,
                $rule === 'positive_integer' => is_int($value) && $value > 0,
                is_array($rule) && is_string($value) => in_array($value, $rule, true),
                default => false,
            };
            if (! $valid) {
                throw new InvalidArgumentException('Support notification event payload is unavailable.');
            }
        }
    }

    public static function register(EventRegistry $events): void
    {
        $events->register(self::TICKET_SUBMITTED, 'support', [
            'ticket_reference' => 'non_empty_string',
            'state' => [SupportTicketState::Submitted->value],
            'support_scope_reference' => 'non_empty_string',
        ]);
        foreach ([
            self::TICKET_AWAITING_CUSTOMER => SupportTicketState::AwaitingCustomer,
            self::TICKET_RESOLVED => SupportTicketState::Resolved,
            self::TICKET_REOPENED => SupportTicketState::InProgress,
        ] as $event => $state) {
            $events->register($event, 'support', [
                'ticket_reference' => 'non_empty_string',
                'state' => [$state->value],
                'support_scope_reference' => 'non_empty_string',
            ]);
        }
        // Integer fields are required by the normative event catalog, but the shared
        // EventRegistry currently has no integer payload rule for these owning events.
        foreach ([
            self::TICKET_CLOSED, self::TICKET_CANCELLED, self::TICKET_REJECTED,
            self::TICKET_CUSTOMER_REPLY, self::TICKET_AGENT_REPLY,
        ] as $event) {
            $events->register($event, 'support');
        }
        $events->register(self::TICKET_ASSIGNMENT_CHANGED, 'support', [
            'ticket_reference' => 'non_empty_string',
            'assignment_reference' => 'non_empty_string',
            'support_scope_reference' => 'non_empty_string',
        ]);
        $events->register(self::TICKET_ESCALATION, 'support', [
            'ticket_reference' => 'non_empty_string',
            'escalation_reference' => 'non_empty_string',
            'state' => array_column(SupportEscalationState::cases(), 'value'),
            'support_scope_reference' => 'non_empty_string',
        ]);
        $events->register(self::TICKET_REQUEST_DECISION, 'support', [
            'ticket_reference' => 'non_empty_string',
            'request_reference' => 'non_empty_string',
            'decision' => [InternalAssistanceRequestState::Accepted->value, InternalAssistanceRequestState::Rejected->value],
            'support_scope_reference' => 'non_empty_string',
        ]);
        $events->register(self::MAJOR_INCIDENT_UPDATED, 'support', [
            'incident_reference' => 'non_empty_string',
            'severity' => ['P1', 'P2', 'P3', 'P4'],
            'state' => array_column(MajorIncidentState::cases(), 'value'),
            'affected_scope_reference' => 'non_empty_string',
            'sanitized_update' => 'non_empty_string',
        ]);
    }
}
