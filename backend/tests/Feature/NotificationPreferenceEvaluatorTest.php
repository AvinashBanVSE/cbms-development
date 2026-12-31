<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\NotificationPreferenceDecision;
use App\Application\Communication\NotificationPreferenceEvaluator;
use App\Application\Communication\NotificationPreferenceFact;
use App\Application\Communication\NotificationPreferenceValue;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class NotificationPreferenceEvaluatorTest extends TestCase
{
    public function test_matching_allow_is_reported_with_deterministic_evidence(): void
    {
        $result = (new NotificationPreferenceEvaluator)->evaluate('account:1', 'main:1', 'ticket.update', 'email', [
            new NotificationPreferenceFact('account:1', 'main:1', 'event', 'event:ticket.updated', NotificationPreferenceValue::Allow, 'pref:2'),
            new NotificationPreferenceFact('account:1', 'main:1', 'purpose', 'ticket.update', NotificationPreferenceValue::Allow, 'pref:1'),
        ], ['event' => ['event:ticket.updated']]);

        self::assertSame(NotificationPreferenceDecision::Allowed, $result->decision);
        self::assertSame(['pref:1', 'pref:2'], $result->evidenceReferences);
        self::assertSame('account:1', $result->recipientAccountReference);
        self::assertSame('main:1', $result->accountContextReference);
    }

    public function test_broad_disable_cannot_be_overridden_by_narrow_allow(): void
    {
        $result = (new NotificationPreferenceEvaluator)->evaluate('account:1', 'main:1', 'ticket.update', 'email', [
            new NotificationPreferenceFact('account:1', 'main:1', 'event', 'event:ticket.updated', NotificationPreferenceValue::Allow, 'pref:event'),
            new NotificationPreferenceFact('account:1', 'main:1', 'global', 'global', NotificationPreferenceValue::Disable, 'pref:global'),
        ], ['event' => ['event:ticket.updated']]);

        self::assertSame(NotificationPreferenceDecision::Disabled, $result->decision);
    }

    public function test_missing_or_inherit_facts_remain_not_configured(): void
    {
        $evaluator = new NotificationPreferenceEvaluator;
        $empty = $evaluator->evaluate('account:1', 'main:1', 'ticket.update', 'email', []);
        $inherited = $evaluator->evaluate('account:1', 'main:1', 'ticket.update', 'email', [
            new NotificationPreferenceFact('account:1', 'main:1', 'purpose', 'ticket.update', NotificationPreferenceValue::Inherit, 'pref:inherit'),
        ]);

        self::assertSame(NotificationPreferenceDecision::NotConfigured, $empty->decision);
        self::assertSame(NotificationPreferenceDecision::NotConfigured, $inherited->decision);
    }

    public function test_preference_from_another_account_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new NotificationPreferenceEvaluator)->evaluate('account:1', 'main:1', 'ticket.update', 'email', [
            new NotificationPreferenceFact('account:2', 'main:1', 'global', 'global', NotificationPreferenceValue::Disable, 'pref:other'),
        ]);
    }

    public function test_unsupported_scope_and_malformed_facts_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new NotificationPreferenceFact('account:1', 'main:1', 'recipient', 'account:1', NotificationPreferenceValue::Allow, 'pref:1');
    }

    public function test_duplicate_effective_scope_is_rejected_as_ambiguous(): void
    {
        $this->expectExceptionMessage('Notification preference facts are ambiguous.');

        (new NotificationPreferenceEvaluator)->evaluate('account:1', 'main:1', 'ticket.update', 'email', [
            new NotificationPreferenceFact('account:1', 'main:1', 'purpose', 'ticket.update', NotificationPreferenceValue::Allow, 'pref:1'),
            new NotificationPreferenceFact('account:1', 'main:1', 'purpose', 'ticket.update', NotificationPreferenceValue::Disable, 'pref:2'),
        ]);
    }

    public function test_fact_from_an_unrelated_registered_scope_is_rejected(): void
    {
        $this->expectExceptionMessage('Notification preference facts are unavailable.');

        (new NotificationPreferenceEvaluator)->evaluate('account:1', 'main:1', 'ticket.update', 'email', [
            new NotificationPreferenceFact('account:1', 'main:1', 'event', 'event:unrelated', NotificationPreferenceValue::Allow, 'pref:unrelated'),
        ], ['event' => ['event:ticket.updated']]);
    }

    public function test_preference_from_another_account_context_is_rejected(): void
    {
        $this->expectExceptionMessage('Notification preference facts are unavailable.');

        (new NotificationPreferenceEvaluator)->evaluate('account:1', 'main:1', 'ticket.update', 'email', [
            new NotificationPreferenceFact('account:1', 'provider:1', 'global', 'global', NotificationPreferenceValue::Disable, 'pref:other-context'),
        ]);
    }
}
