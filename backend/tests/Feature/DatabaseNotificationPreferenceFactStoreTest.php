<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Communication\AuthorizedNotificationPreferenceOperations;
use App\Application\Communication\DatabaseNotificationPreferenceFactStore;
use App\Application\Communication\NotificationPreferenceAssessmentService;
use App\Application\Communication\NotificationPreferenceDecision;
use App\Application\Communication\NotificationPreferenceEvaluator;
use App\Application\Communication\NotificationPreferenceFact;
use App\Application\Communication\NotificationPreferenceValue;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseNotificationPreferenceFactStoreTest extends TestCase
{
    use DatabaseTransactions;

    public function test_preference_changes_append_revisions_and_project_only_latest_scope_fact(): void
    {
        $account = $this->account();
        $store = new DatabaseNotificationPreferenceFactStore;
        $allow = $this->fact($account, NotificationPreferenceValue::Allow, 'preference-evidence-1');
        $disable = $this->fact($account, NotificationPreferenceValue::Disable, 'preference-evidence-2');

        self::assertSame(1, DB::transaction(fn (): int => $store->append($allow, $account, 'allow ticket updates')));
        self::assertSame(1, DB::transaction(fn (): int => $store->append($allow, $account, 'allow ticket updates')));
        self::assertSame(2, DB::transaction(fn (): int => $store->append($disable, $account, 'disable ticket updates')));
        self::assertSame(1, DB::transaction(fn (): int => $store->append($allow, $account, 'retry old allow')));

        $current = $store->currentForAccountContext($account->value, 'context-1');
        self::assertCount(1, $current);
        self::assertSame(NotificationPreferenceValue::Disable, $current[0]->value);
        self::assertSame('preference-evidence-2', $current[0]->evidenceReference);
        self::assertSame(2, DB::table('communication_notification_preference_facts')
            ->where('recipient_account_reference', $account->value)->count());
        foreach (DB::table('communication_notification_preference_facts')
            ->where('recipient_account_reference', $account->value)->pluck('id') as $id) {
            self::assertSame($id, CanonicalIdentifier::fromString($id)->value);
        }
    }

    public function test_preference_writer_rejects_control_characters_in_audit_reason(): void
    {
        $account = $this->account();
        $store = new DatabaseNotificationPreferenceFactStore;
        $fact = $this->fact($account, NotificationPreferenceValue::Allow, 'preference-reason-validation');

        foreach (["line\nbreak", "line\rbreak", "nul\0byte"] as $reason) {
            try {
                DB::transaction(fn (): int => $store->append($fact, $account, $reason));
                self::fail('A control character was accepted in the preference reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Notification preference change is unavailable.', $exception->getMessage());
            }
        }
        self::assertSame(0, DB::table('communication_notification_preference_facts')->count());
    }

    public function test_assessment_uses_persisted_scope_facts_and_broad_disable_wins(): void
    {
        $account = $this->account();
        $store = new DatabaseNotificationPreferenceFactStore;
        DB::transaction(function () use ($store, $account): void {
            $store->append($this->fact($account, NotificationPreferenceValue::Disable,
                'preference-global-disable', 'global', 'global'), $account, 'disable optional notifications');
            $store->append($this->fact($account, NotificationPreferenceValue::Allow,
                'preference-channel-allow', 'channel', 'email'), $account, 'allow email channel');
        });

        $result = (new NotificationPreferenceAssessmentService($store, new NotificationPreferenceEvaluator))
            ->assess($account->value, 'context-1', 'account.security', 'email');

        self::assertSame(NotificationPreferenceDecision::Disabled, $result->decision);
    }

    public function test_assessment_applies_only_explicit_registered_scope_references(): void
    {
        $account = $this->account();
        $store = new DatabaseNotificationPreferenceFactStore;
        DB::transaction(fn (): int => $store->append(
            $this->fact($account, NotificationPreferenceValue::Disable,
                'preference-event-disable', 'event', 'event:security.changed'),
            $account,
            'disable security event notifications',
        ));
        $service = new NotificationPreferenceAssessmentService($store, new NotificationPreferenceEvaluator);

        $unrelated = $service->assess($account->value, 'context-1', 'account.security', 'email');
        $applicable = $service->assess($account->value, 'context-1', 'account.security', 'email', [
            'event' => ['event:security.changed'],
        ]);

        self::assertSame(NotificationPreferenceDecision::NotConfigured, $unrelated->decision);
        self::assertSame(NotificationPreferenceDecision::Disabled, $applicable->decision);
    }

    public function test_owner_operation_requires_the_exact_recipient_account(): void
    {
        $account = $this->account();
        $other = CanonicalIdentifier::generate();
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after,
                string $reason): void
            {
                $this->calls++;
                if ($operation !== 'notification_preferences.change_own' || $actor?->value !== $after['recipient_account_reference']) {
                    throw new InvalidArgumentException('Notification preference authority unavailable.');
                }
            }
        };
        $operations = new AuthorizedNotificationPreferenceOperations(
            new DatabaseNotificationPreferenceFactStore, $guard,
        );

        try {
            $operations->changeOwn($other, $this->fact($account, NotificationPreferenceValue::Disable,
                'foreign-preference-evidence'), 'reject foreign account change');
            self::fail('A different account changed this preference.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Notification preference operation is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, $guard->calls);
        self::assertSame(0, DB::table('communication_notification_preference_facts')->count());
    }

    public function test_own_change_passes_the_central_guard_before_persistence(): void
    {
        $account = $this->account();
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            /** @var array<string,mixed> */
            public array $last = [];

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after,
                string $reason): void
            {
                $this->calls++;
                $this->last = ['operation' => $operation, 'actor' => $actor?->value, ...$after];
            }
        };
        $operations = new AuthorizedNotificationPreferenceOperations(new DatabaseNotificationPreferenceFactStore, $guard);

        self::assertSame(1, $operations->changeOwn($account,
            $this->fact($account, NotificationPreferenceValue::Disable, 'preference-email-disable', 'channel', 'email'),
            'disable email preferences'));
        self::assertSame(1, $guard->calls);
        self::assertSame('notification_preferences.change_own', $guard->last['operation']);
        self::assertSame($account->value, $guard->last['actor']);
        self::assertSame('email', $guard->last['scope_reference']);
        self::assertSame(NotificationPreferenceValue::Disable->value,
            DB::table('communication_notification_preference_facts')->where('recipient_account_reference', $account->value)->value('value'));
    }

    public function test_own_assessment_passes_current_authority_before_returning_preference(): void
    {
        $account = $this->account();
        $store = new DatabaseNotificationPreferenceFactStore;
        DB::transaction(fn (): int => $store->append(
            $this->fact($account, NotificationPreferenceValue::Disable, 'preference-own-read'),
            $account,
            'disable optional notifications',
        ));
        $guard = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after,
                string $reason): void
            {
                $this->calls++;
                if ($operation !== 'notification_preferences.read_own' || $actor?->value !== $after['recipient_account_reference']) {
                    throw new InvalidArgumentException('Notification preference authority unavailable.');
                }
            }
        };
        $operations = new AuthorizedNotificationPreferenceOperations($store, $guard);

        $result = $operations->assessOwn($account, 'context-1', 'account.security', 'email', 'read own preference');

        self::assertSame(NotificationPreferenceDecision::Disabled, $result->decision);
        self::assertSame(1, $guard->calls);
    }

    private function account(): CanonicalIdentifier
    {
        $id = CanonicalIdentifier::generate();
        DB::table('user_masters')->insert([
            'id' => $id->value, 'email' => 'preference-'.strtolower(substr($id->value, 0, 8)).'@example.test',
            'state' => 'Pending Verification', 'version' => 1,
        ]);

        return $id;
    }

    private function fact(
        CanonicalIdentifier $account,
        NotificationPreferenceValue $value,
        string $evidence,
        string $level = 'purpose',
        string $scope = 'account.security',
    ): NotificationPreferenceFact {
        return new NotificationPreferenceFact($account->value, 'context-1', $level, $scope, $value, $evidence);
    }
}
