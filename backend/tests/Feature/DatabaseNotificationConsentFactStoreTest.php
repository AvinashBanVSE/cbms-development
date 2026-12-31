<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationConsentFactStore;
use App\Application\Communication\NotificationConsentFact;
use App\Application\Communication\NotificationConsentOperation;
use App\Application\Communication\NotificationConsentScope;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DatabaseNotificationConsentFactStoreTest extends TestCase
{
    use DatabaseTransactions;

    public function test_append_is_idempotent_and_reads_only_applicable_exact_account_scope(): void
    {
        $store = new DatabaseNotificationConsentFactStore;
        $scope = $this->scope();
        $grant = $this->grant();
        $withdrawal = new NotificationConsentFact(
            NotificationConsentOperation::Withdrawn,
            'account:1', 'main:1', null, null, null, null, null, null,
            CarbonImmutable::parse('2026-12-15T00:00:00Z'), null, 'source:opt-out', 'evidence:withdrawal',
        );
        $store->append($grant);
        $store->append($grant);
        $store->append($withdrawal);
        $store->append($this->grant(account: 'account:2', evidence: 'evidence:foreign-account'));
        $store->append($this->grant(purpose: 'purpose:other', evidence: 'evidence:other-purpose'));

        $facts = $store->forScope($scope);

        $grantId = DB::table('communication_notification_consent_facts')
            ->where('evidence_reference', 'evidence:1')->value('id');
        self::assertIsString($grantId);
        self::assertSame($grantId, CanonicalIdentifier::fromString($grantId)->value);
        self::assertCount(2, $facts);
        self::assertSame(['evidence:1', 'evidence:withdrawal'], array_map(
            static fn (NotificationConsentFact $fact): string => $fact->evidenceReference,
            $facts,
        ));
    }

    public function test_reusing_evidence_identity_for_different_consent_content_is_rejected(): void
    {
        $store = new DatabaseNotificationConsentFactStore;
        $store->append($this->grant());
        $conflict = $this->grant(effectiveAt: '2026-12-02T00:00:00Z');

        $this->expectExceptionMessage('Notification consent evidence identity is conflicting.');
        $store->append($conflict);
    }

    public function test_rejects_corrupt_persisted_fact_instead_of_skipping_it(): void
    {
        DB::table('communication_notification_consent_facts')->insert([
            'id' => '018f0000-0000-7000-8000-000000000001',
            'recipient_account_reference' => 'account:1', 'account_context_reference' => 'main:1',
            'business_context_reference' => null, 'sender_identity_reference' => null, 'purpose' => null,
            'channel' => null, 'endpoint_reference' => null, 'statement_version' => null,
            'operation' => 'withdrawn', 'effective_at' => '2026-12-15T00:00:00Z',
            'valid_until' => null, 'source_reference' => 'source:opt-out', 'evidence_reference' => "\n",
            'recorded_at' => '2026-12-15T00:00:00Z',
        ]);

        $this->expectExceptionMessage('Notification consent evidence is unavailable.');
        (new DatabaseNotificationConsentFactStore)->forScope($this->scope());
    }

    private function scope(): NotificationConsentScope
    {
        return new NotificationConsentScope(
            'account:1', 'main:1', 'org:1', 'sender:1', 'purpose:1', 'email', 'endpoint:1', 'statement:1',
        );
    }

    private function grant(string $account = 'account:1', string $purpose = 'purpose:1',
        string $effectiveAt = '2026-12-01T00:00:00Z', string $evidence = 'evidence:1'): NotificationConsentFact
    {
        return new NotificationConsentFact(
            NotificationConsentOperation::Granted,
            $account, 'main:1', 'org:1', 'sender:1', $purpose, 'email', 'endpoint:1', 'statement:1',
            CarbonImmutable::parse($effectiveAt), CarbonImmutable::parse('2027-01-01T00:00:00Z'),
            'source:consent', $evidence,
        );
    }
}
