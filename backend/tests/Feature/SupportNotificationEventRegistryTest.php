<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\NotificationEventCatalogueStore;
use App\Application\Support\InternalAssistanceRequestState;
use App\Application\Support\MajorIncidentState;
use App\Application\Support\SupportEscalationState;
use App\Application\Support\SupportNotificationExecutionContracts;
use App\Application\Support\SupportTicketState;
use App\Application\Support\SupportNotificationEventRegistry;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class SupportNotificationEventRegistryTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    /** @var list<string> */
    private array $operations = [];

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        $this->operations[] = $operation;
    }

    public function test_support_registry_registers_the_complete_catalog_as_draft_and_is_idempotent(): void
    {
        $actor = CanonicalIdentifier::generate();
        $registry = new SupportNotificationEventRegistry;
        $catalogue = new NotificationEventCatalogueStore($this);

        $first = $registry->registerDrafts($catalogue, $actor, 'register support event contracts');
        $second = $registry->registerDrafts($catalogue, $actor, 'repeat support event contracts');

        self::assertCount(16, $first);
        self::assertSame($first, $second);
        self::assertSame(16, DB::table('communication_event_definitions')->count());
        self::assertSame(16, DB::table('communication_event_definition_history')->count());
        self::assertSame(['draft'], DB::table('communication_event_definitions')->select('state')->distinct()->pluck('state')->all());
        self::assertSame(16, count(array_filter($this->operations,
            static fn (string $operation): bool => $operation === 'notification_event_definitions.register')));
        $internalDefinitions = DB::table('communication_event_definitions')->whereIn('code', [
            'support.ticket.customer_reply', 'support.ticket.agent_reply',
            'support.ticket.escalation', 'support.ticket.request_decision',
        ])->get();
        foreach ($internalDefinitions as $definition) {
            if (! is_string($definition->definition ?? null)) {
                throw new InvalidArgumentException('Notification definition payload is unavailable.');
            }
            $contract = json_decode($definition->definition, true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($contract)) {
                throw new InvalidArgumentException('Notification definition contract is unavailable.');
            }
            self::assertSame([], $contract['recipient_capabilities'] ?? null);
        }
    }

    public function test_support_outbox_payload_contracts_accept_exact_typed_event_facts(): void
    {
        $scope = ['ticket_reference' => 'TKT-100', 'support_scope_reference' => 'provider-100'];
        $payloads = [
            SupportNotificationExecutionContracts::TICKET_SUBMITTED => $scope + [
                'state' => SupportTicketState::Submitted->value,
            ],
            SupportNotificationExecutionContracts::TICKET_AWAITING_CUSTOMER => $scope + [
                'state' => SupportTicketState::AwaitingCustomer->value,
            ],
            SupportNotificationExecutionContracts::TICKET_RESOLVED => $scope + [
                'state' => SupportTicketState::Resolved->value,
            ],
            SupportNotificationExecutionContracts::TICKET_REOPENED => $scope + [
                'state' => SupportTicketState::InProgress->value,
            ],
            SupportNotificationExecutionContracts::TICKET_CLOSED => $scope + [
                'state' => SupportTicketState::Closed->value, 'close_revision' => 2,
            ],
            SupportNotificationExecutionContracts::TICKET_CANCELLED => $scope + [
                'state' => SupportTicketState::Cancelled->value, 'close_revision' => 2,
            ],
            SupportNotificationExecutionContracts::TICKET_REJECTED => $scope + [
                'state' => SupportTicketState::Rejected->value, 'rejection_revision' => 2,
            ],
            SupportNotificationExecutionContracts::TICKET_CUSTOMER_REPLY => $scope + [
                'message_reference' => 'message-100', 'conversation_revision' => 2,
            ],
            SupportNotificationExecutionContracts::TICKET_AGENT_REPLY => $scope + [
                'message_reference' => 'message-101', 'conversation_revision' => 3,
            ],
            SupportNotificationExecutionContracts::TICKET_ASSIGNMENT_CHANGED => $scope + [
                'assignment_reference' => 'assignment-100',
            ],
            SupportNotificationExecutionContracts::TICKET_ESCALATION => $scope + [
                'escalation_reference' => 'escalation-100', 'state' => SupportEscalationState::Pending->value,
            ],
            SupportNotificationExecutionContracts::TICKET_REQUEST_DECISION => $scope + [
                'request_reference' => 'request-100',
                'decision' => InternalAssistanceRequestState::Accepted->value,
            ],
            SupportNotificationExecutionContracts::MAJOR_INCIDENT_UPDATED => [
                'incident_reference' => 'incident-100', 'severity' => 'P1',
                'state' => MajorIncidentState::Reported->value, 'affected_scope_reference' => 'provider-100',
                'sanitized_update' => 'Service interruption reported.',
            ],
        ];

        foreach ($payloads as $event => $payload) {
            SupportNotificationExecutionContracts::assertPayload($event, $payload);
        }
        self::assertCount(13, $payloads);
    }

    public function test_support_outbox_payload_contract_rejects_invalid_revision_types_and_unbound_fields(): void
    {
        $payload = [
            'ticket_reference' => 'TKT-102', 'state' => SupportTicketState::Closed->value,
            'support_scope_reference' => 'provider-102', 'close_revision' => '2',
        ];
        try {
            SupportNotificationExecutionContracts::assertPayload(SupportNotificationExecutionContracts::TICKET_CLOSED, $payload);
            self::fail('A string revision must not satisfy the integer event contract.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }

        $payload['close_revision'] = 2;
        $payload['extra'] = 'unbound';
        $this->expectException(InvalidArgumentException::class);
        SupportNotificationExecutionContracts::assertPayload(SupportNotificationExecutionContracts::TICKET_CLOSED, $payload);
    }
}
