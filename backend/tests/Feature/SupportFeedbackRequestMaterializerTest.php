<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\NotificationEventCatalogueStore;
use App\Application\Communication\NotificationEventDefinitionState;
use App\Application\Communication\NotificationEventOccurrenceStore;
use App\Application\Communication\NotificationTimingLedger;
use App\Application\Communication\SupportNotificationEventOccurrenceProjector;
use App\Application\Support\SupportFeedbackRequestCandidateReader;
use App\Application\Support\SupportFeedbackRequestMaterializer;
use App\Application\Support\SupportNotificationEventCatalog;
use App\Application\Support\SupportTicketLedger;
use App\Application\Support\SupportTicketState;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SupportFeedbackRequestMaterializerTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    /** @var list<array{operation:string,actor:?string,before:array<string,mixed>,after:array<string,mixed>,reason:string}> */
    private array $materializationCalls = [];

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        self::assertNotNull($actor);
        self::assertNotSame('', trim($reason));
        if ($operation === 'support_feedback_requests.materialize') {
            $this->materializationCalls[] = [
                'operation' => $operation, 'actor' => $actor->value,
                'before' => $before, 'after' => $after, 'reason' => $reason,
            ];
        }
    }

    public function test_materializes_one_exact_closed_feedback_request_idempotently_without_dispatch(): void
    {
        $tickets = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $this->activateFeedbackEvent($actor);

        DB::transaction(function () use ($tickets, $ticket, $actor, $policy): void {
            $tickets->materializeSubmitted(
                $ticket, 'SUP-FEEDBACK-MAT-001', 'service_request', 'Closed request', 'Closed details.',
                'requester-feedback-materializer', 'account-feedback-materializer',
                'organization-feedback-materializer', 'unit-feedback-materializer',
                'provider-feedback-materializer', 'provider-feedback-materializer',
                'feedback-materializer-ticket', $actor, 'materialize feedback materializer ticket',
            );
            $tickets->transition($ticket, 1, SupportTicketState::InProgress, $actor, 'start feedback materializer ticket');
            $tickets->transition($ticket, 2, SupportTicketState::Resolved, $actor, 'resolve feedback materializer ticket');
            $tickets->transition($ticket, 3, SupportTicketState::Closed, $actor, 'close feedback materializer ticket');

            $deniedAuthority = new class implements AuthorityChangeGuard
            {
                public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                    array $after, string $reason): void
                {
                    throw new \InvalidArgumentException('Support feedback request authority denied.');
                }
            };
            try {
                (new SupportFeedbackRequestMaterializer(
                    new SupportFeedbackRequestCandidateReader, new NotificationTimingLedger,
                    new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
                    $deniedAuthority,
                ))->materialize($ticket, $policy, $actor, 'deny feedback request materialization');
                self::fail('Unauthorized feedback request materialization succeeded.');
            } catch (\InvalidArgumentException $exception) {
                self::assertSame('Support feedback request authority denied.', $exception->getMessage());
            }
            self::assertSame(0, DB::table('communication_notification_schedule_occurrences')
                ->where('idempotency_key', 'support_feedback_request_'.$ticket->value.'_4')->count());

            $materializer = new SupportFeedbackRequestMaterializer(
                new SupportFeedbackRequestCandidateReader, new NotificationTimingLedger,
                new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
                $this,
            );
            $first = $materializer->materialize($ticket, $policy, $actor, 'materialize feedback request');
            $second = $materializer->materialize($ticket, $policy, $actor, 'replay feedback request');

            self::assertNotNull($first);
            self::assertSame($ticket->value, $first['ticket']);
            self::assertSame(4, $first['closed_revision']);
            self::assertFalse($first['materialized']);
            self::assertNotNull($second);
            self::assertSame($first['occurrence'], $second['occurrence']);
            self::assertTrue($second['materialized']);
            self::assertSame(1, DB::table('communication_notification_schedule_occurrences')
                ->where('idempotency_key', 'support_feedback_request_'.$ticket->value.'_4')->count());
            self::assertSame(1, DB::table('communication_event_occurrences')->where('id', $first['occurrence'])->count());
            self::assertSame(0, DB::table('communication_notification_intents')
                ->where('idempotency_key', 'support_feedback_request_'.$ticket->value.'_4')->count());
            self::assertCount(2, $this->materializationCalls);
            foreach ($this->materializationCalls as $call) {
                self::assertSame('support_feedback_requests.materialize', $call['operation']);
                self::assertSame($actor->value, $call['actor']);
                self::assertSame($ticket->value, $call['before']['record_id']);
                self::assertSame('organization-feedback-materializer', $call['before']['scope_reference']);
                self::assertSame(4, $call['before']['revision']);
                self::assertSame($call['before'], array_intersect_key($call['after'], $call['before']));
                self::assertSame(4, $call['after']['closed_revision']);
                self::assertSame($policy->value, $call['after']['policy_version_reference']);
            }
        });
    }

    public function test_materializer_does_not_create_feedback_request_for_an_open_ticket(): void
    {
        $tickets = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();

        DB::transaction(function () use ($tickets, $ticket, $actor, $policy): void {
            $tickets->materializeSubmitted(
                $ticket, 'SUP-FEEDBACK-MAT-002', 'question', 'Open question', 'Open details.',
                'requester-feedback-materializer-2', 'account-feedback-materializer-2',
                'organization-feedback-materializer-2', 'unit-feedback-materializer-2',
                'provider-feedback-materializer-2', 'provider-feedback-materializer-2',
                'feedback-materializer-ticket-2', $actor, 'materialize open feedback materializer ticket',
            );

            $materializer = new SupportFeedbackRequestMaterializer(
                new SupportFeedbackRequestCandidateReader, new NotificationTimingLedger,
                new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
                $this,
            );

            self::assertNull($materializer->materialize(
                $ticket, $policy, $actor, 'do not materialize open feedback request',
            ));
            self::assertSame(0, DB::table('communication_notification_schedule_occurrences')
                ->where('idempotency_key', 'like', 'support_feedback_request_'.$ticket->value.'%')->count());
        });
    }

    public function test_missing_feedback_event_contract_rolls_back_the_scheduled_occurrence(): void
    {
        $tickets = new SupportTicketLedger;
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        DB::transaction(function () use ($tickets, $ticket, $actor): void {
            $tickets->materializeSubmitted(
                $ticket, 'SUP-FEEDBACK-MAT-003', 'service_request', 'Closed request', 'Closed details.',
                'requester-feedback-materializer-3', 'account-feedback-materializer-3',
                'organization-feedback-materializer-3', 'unit-feedback-materializer-3',
                'provider-feedback-materializer-3', 'provider-feedback-materializer-3',
                'feedback-materializer-ticket-3', $actor, 'materialize feedback materializer ticket',
            );
            $tickets->transition($ticket, 1, SupportTicketState::InProgress, $actor, 'start feedback materializer ticket');
            $tickets->transition($ticket, 2, SupportTicketState::Resolved, $actor, 'resolve feedback materializer ticket');
            $tickets->transition($ticket, 3, SupportTicketState::Closed, $actor, 'close feedback materializer ticket');
        });

        try {
            (new SupportFeedbackRequestMaterializer(
                new SupportFeedbackRequestCandidateReader, new NotificationTimingLedger,
                new SupportNotificationEventOccurrenceProjector(new NotificationEventOccurrenceStore($this)),
                $this,
            ))->materialize($ticket, $policy, $actor, 'reject missing feedback event contract');
            self::fail('Feedback schedule was materialized without its registered event contract.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Support notification event definition is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('communication_notification_schedule_occurrences')
            ->where('idempotency_key', 'support_feedback_request_'.$ticket->value.'_4')->count());
    }

    private function activateFeedbackEvent(CanonicalIdentifier $actor): void
    {
        $catalogue = new NotificationEventCatalogueStore($this);
        $definition = SupportNotificationEventCatalog::definitions()['support.feedback.requested'];
        $event = $catalogue->register(
            'support.feedback.requested', $definition['friendly_name'], $definition['description'],
            $definition['contract'], $actor, 'register support feedback event',
        );
        $catalogue->transition($event, 1, NotificationEventDefinitionState::Active,
            ['review' => 'support feedback event contract reviewed'], $actor, 'activate support feedback event');
    }
}
