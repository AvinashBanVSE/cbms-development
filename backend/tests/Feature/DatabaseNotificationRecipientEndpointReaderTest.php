<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationRecipientEndpointReader;
use App\Application\Communication\NotificationRecipientCandidate;
use App\Application\Communication\NotificationRecipientCapabilityContract;
use App\Application\Communication\NotificationRecipientEmailResolutionService;
use App\Application\Communication\NotificationRecipientSelection;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DatabaseNotificationRecipientEndpointReaderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_a_current_verified_email_is_returned_and_endpoint_reference_is_address_bound(): void
    {
        $account = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now('UTC');
        DB::table('user_masters')->insert([
            'id' => $account->value,
            'email' => 'verified-recipient@example.test',
            'email_verified' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $candidate = new NotificationRecipientCandidate(
            $account->value, 'main', CanonicalIdentifier::generate()->value, 'eligibility.fixture',
        );

        $endpoint = (new DatabaseNotificationRecipientEndpointReader)->verifiedEmailFor($candidate);

        self::assertNotNull($endpoint);
        self::assertSame($account->value, $endpoint->recipientReference);
        self::assertSame('email', $endpoint->channel);
        self::assertSame('verified-recipient@example.test', $endpoint->destination);
        self::assertMatchesRegularExpression('/^email-endpoint\.[a-f0-9]{64}$/D', $endpoint->endpointReference);
        self::assertStringNotContainsString($endpoint->destination, $endpoint->endpointReference);

        $capability = new NotificationRecipientCapabilityContract(
            'test.account.recipients', 'specific_user', 'main', 'account.security',
            'verified_account', 'account_identity',
        );
        $selection = new NotificationRecipientSelection($capability, 'account.security', $candidate->contextReference, [$candidate]);
        $resolved = (new NotificationRecipientEmailResolutionService(new DatabaseNotificationRecipientEndpointReader))
            ->resolve($selection);
        self::assertCount(1, $resolved);
        self::assertSame($endpoint->endpointReference, $resolved[0]->endpointReference);

        DB::table('user_masters')->where('id', $account->value)->update(['email' => 'changed-recipient@example.test']);
        $changed = (new DatabaseNotificationRecipientEndpointReader)->verifiedEmailFor($candidate);
        self::assertNotNull($changed);
        self::assertNotSame($endpoint->endpointReference, $changed->endpointReference);
    }

    public function test_missing_unverified_or_non_account_candidate_has_no_endpoint(): void
    {
        $account = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now('UTC');
        DB::table('user_masters')->insert([
            'id' => $account->value,
            'email' => 'unverified-recipient@example.test',
            'email_verified' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $reader = new DatabaseNotificationRecipientEndpointReader;
        $candidate = static fn (string $reference): NotificationRecipientCandidate => new NotificationRecipientCandidate(
            $reference, 'main', CanonicalIdentifier::generate()->value, 'eligibility.fixture',
        );

        self::assertNull($reader->verifiedEmailFor($candidate($account->value)));
        self::assertNull($reader->verifiedEmailFor($candidate(CanonicalIdentifier::generate()->value)));
        self::assertNull($reader->verifiedEmailFor($candidate('external-recipient-reference')));
    }

    public function test_email_resolution_rejects_a_partial_plan_when_any_selected_candidate_lacks_a_verified_endpoint(): void
    {
        $verified = CanonicalIdentifier::generate();
        $unverified = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now('UTC');
        DB::table('user_masters')->insert([
            ['id' => $verified->value, 'email' => 'verified-plan@example.test', 'email_verified' => true,
                'created_at' => $now, 'updated_at' => $now],
            ['id' => $unverified->value, 'email' => 'unverified-plan@example.test', 'email_verified' => false,
                'created_at' => $now, 'updated_at' => $now],
        ]);
        $capability = new NotificationRecipientCapabilityContract(
            'test.account.recipients', 'specific_user', 'main', 'account.security',
            'verified_account', 'account_identity',
        );
        $candidates = [
            new NotificationRecipientCandidate($verified->value, 'main', 'portal.fixture', 'eligibility.verified'),
            new NotificationRecipientCandidate($unverified->value, 'main', 'portal.fixture', 'eligibility.unverified'),
        ];
        usort($candidates, static fn (NotificationRecipientCandidate $left, NotificationRecipientCandidate $right): int =>
            strcmp($left->reference, $right->reference));
        $selection = new NotificationRecipientSelection($capability, 'account.security', 'portal.fixture', $candidates);

        $this->expectExceptionMessage('Notification email recipient endpoint is unavailable.');
        (new NotificationRecipientEmailResolutionService(new DatabaseNotificationRecipientEndpointReader))
            ->resolve($selection);
    }
}
