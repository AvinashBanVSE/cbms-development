<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationSpecificUserEligibilityReader;
use App\Application\Communication\DatabaseNotificationContextRecipientEligibilityReader;
use App\Application\Communication\DatabaseNotificationRoleRecipientEligibilityReader;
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

    public function test_event_time_selection_still_requires_the_account_to_be_currently_active(): void
    {
        [$account, $portal, $occurredAt] = $this->activeMainAccount();
        $reader = new DatabaseNotificationSpecificUserEligibilityReader;
        self::assertNotNull($reader->eligibleCandidate(
            $account->value, 'main', $portal->value, 'account.security', 'event', $occurredAt,
        ));

        $suspension = CanonicalIdentifier::generate();
        $suspendedAt = CarbonImmutable::now('UTC');
        DB::table('user_account_history')->insert([
            'operation_id' => $suspension->value, 'user_id' => $account->value,
            'prior_state' => 'Active', 'next_state' => 'Suspended', 'version' => 3,
            'actor_reference' => 'fixture-owner', 'reason' => 'Suspend isolated eligibility fixture',
            'effective_at' => $suspendedAt, 'recorded_at' => $suspendedAt,
        ]);
        DB::table('user_masters')->where('id', $account->value)->update([
            'state' => 'Suspended', 'version' => 3, 'lifecycle_operation_id' => $suspension->value,
            'lifecycle_actor' => 'fixture-owner', 'lifecycle_reason' => 'Suspend isolated eligibility fixture',
            'lifecycle_at' => $suspendedAt,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertNull($reader->eligibleCandidate(
            $account->value, 'main', $portal->value, 'account.security', 'event', $occurredAt,
        ));
    }

    public function test_role_reader_resolves_only_active_exact_scope_assignments(): void
    {
        [$account, $portal, $occurredAt] = $this->activeMainAccount();
        $role = CanonicalIdentifier::generate();
        $assignment = CanonicalIdentifier::generate();
        $createdAt = $occurredAt->subSecond();
        DB::table('authorization_roles')->insert([
            'id' => $role->value, 'owner_kind' => 'main', 'owner_id' => $portal->value,
            'name' => 'Notification recipient fixture', 'state' => 'Active', 'version' => 1,
        ]);
        DB::table('authorization_role_versions')->insert([
            'role_id' => $role->value, 'version' => 1, 'name' => 'Notification recipient fixture',
            'description' => 'Isolated synthetic recipient authority fixture.', 'state' => 'Active',
            'template_id' => null, 'template_version' => null, 'permission_ids' => '[]', 'recorded_at' => $createdAt,
        ]);
        DB::table('authorization_role_assignments')->insert([
            'id' => $assignment->value, 'role_id' => $role->value,
            'account_id' => $account->value, 'created_at' => $createdAt,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $reader = new DatabaseNotificationRoleRecipientEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );

        $current = $reader->eligibleCandidates(
            $role->value, 'main', $portal->value, 'account.security', 'current_authorized', null,
        );
        $atEvent = $reader->eligibleCandidates(
            $role->value, 'main', $portal->value, 'account.security', 'event', $occurredAt,
        );
        $foreignScope = $reader->eligibleCandidates(
            $role->value, 'main', CanonicalIdentifier::generate()->value,
            'account.security', 'current_authorized', null,
        );

        self::assertCount(1, $current);
        self::assertCount(1, $atEvent);
        self::assertSame($account->value, $current[0]->reference);
        self::assertSame($portal->value, $current[0]->contextReference);
        self::assertSame([], $foreignScope);

        DB::table('authorization_role_assignments')->where('id', $assignment->value)->update([
            'ended_at' => CarbonImmutable::now('UTC'),
        ]);
        self::assertSame([], $reader->eligibleCandidates(
            $role->value, 'main', $portal->value, 'account.security', 'event', $occurredAt,
        ));
    }

    public function test_context_reader_selects_only_accounts_bound_to_the_requested_portal(): void
    {
        [$account, $portal] = $this->activeMainAccount();
        $reader = new DatabaseNotificationContextRecipientEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );

        $candidates = $reader->eligibleInExactContext(
            'main', $portal->value, 'account.security', 'current_authorized', null,
        );
        $foreignScope = $reader->eligibleInExactContext(
            'main', CanonicalIdentifier::generate()->value,
            'account.security', 'current_authorized', null,
        );

        self::assertCount(1, $candidates);
        self::assertSame($account->value, $candidates[0]->reference);
        self::assertSame($portal->value, $candidates[0]->contextReference);
        self::assertSame([], $foreignScope);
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
