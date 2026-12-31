<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationSpecificUserEligibilityReader;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DatabaseNotificationSpecificUserEligibilityReaderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_current_active_account_requires_the_exact_main_portal_binding(): void
    {
        [$account, $portal, $occurredAt] = $this->activeMainAccount();
        $reader = new DatabaseNotificationSpecificUserEligibilityReader;

        $candidate = $reader->eligibleCandidate(
            $account->value, 'main', $portal->value, 'account.security', 'current_authorized', null,
        );
        $wrongScope = $reader->eligibleCandidate(
            $account->value, 'main', CanonicalIdentifier::generate()->value,
            'account.security', 'current_authorized', null,
        );
        $eventCandidate = $reader->eligibleCandidate(
            $account->value, 'main', $portal->value, 'account.security', 'event', $occurredAt,
        );

        self::assertNotNull($candidate);
        self::assertSame($account->value, $candidate->reference);
        self::assertSame('main', $candidate->context);
        self::assertSame($portal->value, $candidate->contextReference);
        self::assertStringStartsWith('notification-eligibility.sha256:', $candidate->eligibilityEvidenceReference);
        self::assertNull($wrongScope);
        self::assertNotNull($eventCandidate);
    }

    public function test_event_time_before_activation_and_missing_event_time_are_ineligible(): void
    {
        [$account, $portal, $occurredAt] = $this->activeMainAccount();
        $reader = new DatabaseNotificationSpecificUserEligibilityReader;

        self::assertNull($reader->eligibleCandidate(
            $account->value,
            'main',
            $portal->value,
            'account.security',
            'event',
            $occurredAt->subSeconds(2),
        ));
        self::assertNull($reader->eligibleCandidate(
            $account->value, 'main', $portal->value, 'account.security', 'event', null,
        ));
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,CarbonImmutable} */
    private function activeMainAccount(): array
    {
        $now = CarbonImmutable::now('UTC');
        $createdAt = $now->subSeconds(5);
        $activatedAt = $now->subSeconds(2);
        $target = CanonicalIdentifier::generate();
        $portal = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $owner = CanonicalIdentifier::generate();
        $ownershipSet = CanonicalIdentifier::generate();
        DB::table('installation_controls')->insert([
            'target_id' => $target->value, 'state' => 'uninitialized', 'generation' => 1,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('owner_masters')->insert([
            'id' => $owner->value, 'owner_type' => 'individual', 'official_name' => 'Eligibility Fixture Owner',
            'version' => 1, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('ownership_sets')->insert([
            'id' => $ownershipSet->value, 'business_type' => 'main', 'business_id' => $portal->value,
            'version' => 1, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('ownership_links')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'set_id' => $ownershipSet->value,
            'owner_id' => $owner->value, 'created_at' => $createdAt,
        ]);
        DB::table('main_portal_identity')->insert([
            'slot' => 1, 'id' => $portal->value, 'target_id' => $target->value,
            'ownership_set_id' => $ownershipSet->value, 'legal_name' => 'Eligibility Fixture Portal',
            'legal_form' => 'Private Limited', 'created_at' => $createdAt,
        ]);
        DB::table('user_masters')->insert([
            'id' => $account->value, 'email' => $account->value.'@example.test',
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('main_account_bindings')->insert([
            'user_id' => $account->value, 'portal_id' => $portal->value, 'created_at' => $createdAt,
        ]);
        $operation = CanonicalIdentifier::generate();
        DB::table('user_account_history')->insert([
            'operation_id' => $operation->value, 'user_id' => $account->value,
            'prior_state' => 'Pending Verification', 'next_state' => 'Active', 'version' => 2,
            'actor_reference' => 'fixture-owner', 'reason' => 'Activate isolated eligibility fixture',
            'effective_at' => $activatedAt, 'recorded_at' => $activatedAt,
        ]);
        DB::table('user_masters')->where('id', $account->value)->update([
            'state' => 'Active', 'email_verified' => true, 'version' => 2,
            'lifecycle_operation_id' => $operation->value, 'lifecycle_actor' => 'fixture-owner',
            'lifecycle_reason' => 'Activate isolated eligibility fixture', 'lifecycle_at' => $activatedAt,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        return [$account, $portal, $activatedAt->addSecond()];
    }
}
