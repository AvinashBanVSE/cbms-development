<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseInternalNotificationInboxWriter;
use App\Application\Communication\InternalNotificationPersistenceWorkflow;
use App\Application\Communication\NotificationDeliveryLedger;
use App\Application\Communication\NotificationDeliveryEvidenceType;
use App\Application\Communication\NotificationDeliveryAttemptOutcome;
use App\Application\Communication\RenderedMessage;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseInternalNotificationInboxWriterTest extends TestCase
{
    use DatabaseTransactions;

    public function test_in_app_delivery_persists_one_exact_context_bound_item_and_replay_is_idempotent(): void
    {
        $delivery = $this->delivery();
        $writer = new DatabaseInternalNotificationInboxWriter;
        $message = $this->message();
        $actor = CanonicalIdentifier::generate();
        $worker = DB::table('communication_notification_deliveries')->where('id', $delivery->value)->value('claimed_by');
        $worker = CanonicalIdentifier::fromString($worker);

        $first = DB::transaction(fn (): string => $writer->persist($delivery, $worker, $message, $actor, 'persist internal notice'));
        $replay = DB::transaction(fn (): string => $writer->persist($delivery, $worker, $message, $actor, 'persist internal notice'));

        self::assertSame($first, $replay);
        $item = DB::table('communication_notification_inbox_items')->where('id', $first)->first();
        self::assertNotNull($item);
        self::assertSame('recipient.fixture', $item->recipient_reference);
        self::assertSame('main', $item->recipient_context_kind);
        self::assertSame('portal.fixture', $item->recipient_context_reference);
        self::assertSame('eligibility.fixture', $item->recipient_eligibility_evidence_reference);
        self::assertSame('This is a test notification.', $item->content);
        self::assertSame(hash('sha256', $item->content), $item->content_digest);
    }

    public function test_conflicting_replay_does_not_replace_persisted_content(): void
    {
        $delivery = $this->delivery();
        $writer = new DatabaseInternalNotificationInboxWriter;
        $actor = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::fromString(DB::table('communication_notification_deliveries')
            ->where('id', $delivery->value)->value('claimed_by'));
        DB::transaction(fn (): string => $writer->persist($delivery, $worker, $this->message(), $actor, 'persist internal notice'));

        try {
            DB::transaction(fn (): string => $writer->persist($delivery, $worker,
                new RenderedMessage('template.notice', 1, 'in_app', 'support.ticket', 'en', 'text', 'Changed content.'),
                $actor, 'persist internal notice'));
            self::fail('A conflicting content replay was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Internal notification persistence replay conflicts.', $exception->getMessage());
        }
        self::assertSame('This is a test notification.', DB::table('communication_notification_inbox_items')
            ->where('delivery_id', $delivery->value)->value('content'));
    }

    public function test_inbox_content_is_immutable_after_persistence(): void
    {
        $delivery = $this->delivery();
        $actor = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::fromString(DB::table('communication_notification_deliveries')
            ->where('id', $delivery->value)->value('claimed_by'));
        $item = DB::transaction(fn (): string => (new DatabaseInternalNotificationInboxWriter)->persist(
            $delivery, $worker, $this->message(), $actor, 'persist internal notice'));

        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table('communication_notification_inbox_items')->where('id', $item)->update(['content' => 'Changed content.']);
    }

    public function test_successful_internal_persistence_records_evidence_for_the_exact_dispatching_attempt(): void
    {
        $delivery = $this->delivery();
        $actor = CanonicalIdentifier::generate();
        $worker = CanonicalIdentifier::fromString(DB::table('communication_notification_deliveries')
            ->where('id', $delivery->value)->value('claimed_by'));
        $ledger = new NotificationDeliveryLedger;
        $attempt = DB::transaction(function () use ($ledger, $delivery, $worker, $actor): CanonicalIdentifier {
            $attempt = $ledger->prepareAttempt($delivery, 2, $worker, 'prepare in-app attempt');
            $ledger->beginAttempt($attempt, 1, $worker, 'begin in-app attempt');

            return $attempt;
        });
        $workflow = new InternalNotificationPersistenceWorkflow(new DatabaseInternalNotificationInboxWriter, $ledger);

        $item = DB::transaction(fn (): string => $workflow->persist(
            $delivery, $attempt, $worker, $this->message(), $actor, 'persist internal notice'));

        $evidence = DB::table('communication_notification_delivery_evidence')->where('attempt_id', $attempt->value)->first();
        self::assertNotNull($evidence);
        self::assertSame(NotificationDeliveryEvidenceType::InternalPersistenceConfirmed->value, $evidence->evidence_type);
        self::assertSame('inbox-item.'.$item, $evidence->evidence_reference);
        self::assertNull($evidence->provider_reference);
        $attemptRow = DB::table('communication_notification_delivery_attempts')->where('id', $attempt->value)->first();
        self::assertSame('closed', $attemptRow->state);
        self::assertSame(NotificationDeliveryAttemptOutcome::InternallyPersisted->value, $attemptRow->outcome);
        self::assertSame('completed', DB::table('communication_notification_deliveries')
            ->where('id', $delivery->value)->value('state'));
    }

    public function test_writer_rejects_non_in_app_and_expired_claims(): void
    {
        $writer = new DatabaseInternalNotificationInboxWriter;
        $actor = CanonicalIdentifier::generate();
        $emailDelivery = $this->delivery('email');
        $worker = CanonicalIdentifier::fromString(DB::table('communication_notification_deliveries')
            ->where('id', $emailDelivery->value)->value('claimed_by'));
        try {
            DB::transaction(fn (): string => $writer->persist($emailDelivery, $worker, $this->message(), $actor, 'persist internal notice'));
            self::fail('An external delivery was persisted into the internal inbox.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Claimed In-app notification delivery is unavailable.', $exception->getMessage());
        }

        $expiredDelivery = $this->delivery('in_app', CarbonImmutable::now()->subMinute());
        $expiredWorker = CanonicalIdentifier::fromString(DB::table('communication_notification_deliveries')
            ->where('id', $expiredDelivery->value)->value('claimed_by'));
        try {
            DB::transaction(fn (): string => $writer->persist($expiredDelivery, $expiredWorker, $this->message(), $actor, 'persist internal notice'));
            self::fail('An expired delivery claim was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Claimed In-app notification delivery is unavailable.', $exception->getMessage());
        }
    }

    private function delivery(string $channel = 'in_app', ?CarbonImmutable $claimedUntil = null): CanonicalIdentifier
    {
        $id = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        DB::table('communication_notification_deliveries')->insert([
            'id' => $id->value,
            'source_occurrence_id' => CanonicalIdentifier::generate()->value,
            'policy_version_id' => CanonicalIdentifier::generate()->value,
            'recipient_reference' => 'recipient.fixture',
            'recipient_context_kind' => 'main',
            'recipient_context_reference' => 'portal.fixture',
            'recipient_eligibility_evidence_reference' => 'eligibility.fixture',
            'purpose' => 'support.ticket',
            'channel' => $channel,
            'state' => 'processing',
            'idempotency_key' => 'inbox-delivery-'.$id->value,
            'revision' => 2,
            'claimed_by' => $actor->value,
            'claimed_until' => $claimedUntil ?? CarbonImmutable::now()->addMinutes(5),
            'actor_reference' => $actor->value,
            'reason' => 'claimed in-app delivery fixture',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        return $id;
    }

    private function message(): RenderedMessage
    {
        return new RenderedMessage('template.notice', 1, 'in_app', 'support.ticket', 'en', 'text',
            'This is a test notification.');
    }
}
