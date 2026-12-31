<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\NotificationTimingLedger;
use App\Application\Support\SupportResolutionReminderCandidateReader;
use App\Application\Support\SupportResolutionReminderMaterializer;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class SupportResolutionReminderMaterializerTest extends TestCase
{
    use DatabaseTransactions;

    public function test_materializes_both_resolution_reminders_idempotently_without_dispatch(): void
    {
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $policy = CanonicalIdentifier::generate();
        $resolvedAt = CarbonImmutable::parse('2027-01-01T10:00:00Z');
        DB::table('support_tickets')->insert([
            'id' => $ticket->value, 'ticket_reference' => 'SUP-REMINDER-MAT-001', 'ticket_type' => 'service_request',
            'subject' => 'Materialize reminder', 'description' => 'Materialize reminder description',
            'requester_reference' => 'requester-reference', 'account_context_reference' => 'account-context',
            'scope_reference' => 'support-scope', 'affected_entity_reference' => 'affected-entity',
            'original_provider_reference' => 'provider-reference', 'current_provider_reference' => 'provider-reference',
            'state' => 'resolved', 'revision' => 2, 'idempotency_key' => 'support-reminder-materializer',
            'actor_reference' => $actor->value, 'reason' => 'record resolved support ticket',
            'created_at' => $resolvedAt->subDay(), 'updated_at' => $resolvedAt,
        ]);
        DB::table('support_ticket_history')->insert([
            ['id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value, 'revision' => 1,
                'from_state' => null, 'to_state' => 'submitted', 'actor_reference' => $actor->value,
                'reason' => 'record submitted support ticket', 'snapshot' => '{}',
                'recorded_at' => $resolvedAt->subDay()],
            ['id' => CanonicalIdentifier::generate()->value, 'ticket_id' => $ticket->value, 'revision' => 2,
                'from_state' => 'in_progress', 'to_state' => 'resolved', 'actor_reference' => $actor->value,
                'reason' => 'record resolved support ticket', 'snapshot' => '{}', 'recorded_at' => $resolvedAt],
        ]);

        $deniedAuthority = new class implements AuthorityChangeGuard
        {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                throw new \InvalidArgumentException('Support reminder authority denied.');
            }
        };
        try {
            (new SupportResolutionReminderMaterializer(
                new SupportResolutionReminderCandidateReader, new NotificationTimingLedger, $deniedAuthority,
            ))->materialize($ticket, $policy, $actor, 'deny reminder materialization');
            self::fail('Unauthorized reminder materialization succeeded.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('Support reminder authority denied.', $exception->getMessage());
        }
        self::assertSame(0, DB::table('communication_notification_schedule_occurrences')
            ->where('idempotency_key', 'like', 'support_resolution_reminder_'.$ticket->value.'%')->count());

        $authority = new class implements AuthorityChangeGuard
        {
            public array $requests = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->requests[] = [$operation, $actor?->value, $before, $after, $reason];
            }
        };
        $materializer = new SupportResolutionReminderMaterializer(
            new SupportResolutionReminderCandidateReader, new NotificationTimingLedger, $authority,
        );
        $first = $materializer->materialize($ticket, $policy, $actor, 'materialize resolution reminders');
        $second = $materializer->materialize($ticket, $policy, $actor, 'replay resolution reminders');

        self::assertSame([3, 6], array_column($first, 'day'));
        self::assertSame([false, false], array_column($first, 'materialized'));
        self::assertSame([true, true], array_column($second, 'materialized'));
        self::assertSame(2, DB::table('communication_notification_schedule_occurrences')
            ->where('idempotency_key', 'like', 'support_resolution_reminder_'.$ticket->value.'%')->count());
        self::assertSame(0, DB::table('communication_notification_intents')
            ->where('idempotency_key', 'like', 'support_resolution_reminder_'.$ticket->value.'%')->count());
        self::assertCount(4, $authority->requests);
        foreach ($authority->requests as [$operation, $authorizedActor, $before, $after, $reason]) {
            self::assertSame('support_resolution_reminders.materialize', $operation);
            self::assertSame($actor->value, $authorizedActor);
            self::assertSame($ticket->value, $before['record_id']);
            self::assertSame('support-scope', $before['scope_reference']);
            self::assertSame(2, $before['revision']);
            self::assertSame($before, array_intersect_key($after, $before));
            self::assertContains($after['reminder_day'], [3, 6]);
            self::assertSame($policy->value, $after['policy_version_reference']);
            self::assertNotSame('', $reason);
        }
    }
}
