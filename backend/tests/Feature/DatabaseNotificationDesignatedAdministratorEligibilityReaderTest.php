<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Communication\DatabaseNotificationDesignatedAdministratorEligibilityReader;
use App\Application\Communication\DatabaseNotificationSpecificUserEligibilityReader;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class DatabaseNotificationDesignatedAdministratorEligibilityReaderTest extends TestCase
{
    use DatabaseTransactions;

    public function test_missing_exact_designation_does_not_fall_back_to_an_owner_or_other_administrator(): void
    {
        $reader = new DatabaseNotificationDesignatedAdministratorEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );

        self::assertNull($reader->designatedAdministrator(
            'organization', CanonicalIdentifier::generate()->value, 'support.communication',
            'current_authorized', null,
        ));
        self::assertNull($reader->designatedAdministrator(
            'provider', CanonicalIdentifier::generate()->value, 'support.communication',
            'current_authorized', null,
        ));
    }

    public function test_unknown_context_invalid_purpose_and_missing_event_time_are_ineligible(): void
    {
        $reader = new DatabaseNotificationDesignatedAdministratorEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );
        $scope = CanonicalIdentifier::generate()->value;

        self::assertNull($reader->designatedAdministrator(
            'main', $scope, 'support.communication', 'current_authorized', null,
        ));
        self::assertNull($reader->designatedAdministrator(
            'organization', $scope, 'invalid purpose', 'current_authorized', null,
        ));
        self::assertNull($reader->designatedAdministrator(
            'organization', $scope, 'support.communication', 'event', null,
        ));
        self::assertNull($reader->designatedAdministrator(
            'organization', $scope, 'support.communication', 'unregistered_basis',
            CarbonImmutable::now('UTC'),
        ));
    }

    public function test_active_exact_provider_and_organization_designations_resolve_for_current_and_event_time(): void
    {
        $reader = new DatabaseNotificationDesignatedAdministratorEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );
        foreach (['provider', 'organization'] as $context) {
            [$account, $scope, $occurredAt] = $this->activeDesignatedAccount($context);

            $current = $reader->designatedAdministrator(
                $context, $scope->value, 'support.communication', 'current_authorized', null,
            );
            $atEvent = $reader->designatedAdministrator(
                $context, $scope->value, 'support.communication', 'event', $occurredAt,
            );

            self::assertNotNull($current);
            self::assertNotNull($atEvent);
            self::assertSame($account->value, $current->reference);
            self::assertSame($account->value, $atEvent->reference);
            self::assertSame($context, $current->context);
            self::assertSame($context, $atEvent->context);
            self::assertSame($scope->value, $current->contextReference);
            self::assertSame($scope->value, $atEvent->contextReference);
            self::assertNull($reader->designatedAdministrator(
                $context, $scope->value, 'support.communication', 'event', $occurredAt->subMinutes(2),
            ));
        }
    }

    public function test_replaced_designation_resolves_the_historical_account_at_event_time(): void
    {
        $reader = new DatabaseNotificationDesignatedAdministratorEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );
        [$previous, $scope, $occurredAt] = $this->activeDesignatedAccount('provider');
        $successor = $this->activeAccountForScope('provider', $scope);
        $designation = DB::table('administrative_designations')->where('business_id', $scope->value)
            ->where('context_kind', 'provider')->first(['id']);
        self::assertNotNull($designation);
        DB::table('administrative_designation_history')->insert([
            'designation_id' => $designation->id, 'version' => 2,
            'previous_account_id' => $previous->value, 'successor_account_id' => $successor->value,
            'actor_id' => $previous->value, 'actor_context_id' => $scope->value,
            'reason' => 'synthetic test administrator replacement', 'recorded_at' => CarbonImmutable::now('UTC'),
        ]);
        DB::table('administrative_designations')->where('id', $designation->id)->update([
            'account_id' => $successor->value, 'version' => 2,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $historical = $reader->designatedAdministrator(
            'provider', $scope->value, 'support.communication', 'event', $occurredAt,
        );
        $current = $reader->designatedAdministrator(
            'provider', $scope->value, 'support.communication', 'current_authorized', null,
        );

        self::assertNotNull($historical);
        self::assertNotNull($current);
        self::assertSame($previous->value, $historical->reference);
        self::assertSame($successor->value, $current->reference);
    }

    public function test_event_time_selection_rejects_a_context_that_is_now_suspended(): void
    {
        $reader = new DatabaseNotificationDesignatedAdministratorEligibilityReader(
            new DatabaseNotificationSpecificUserEligibilityReader,
        );
        [, $scope, $occurredAt] = $this->activeDesignatedAccount('provider');
        self::assertNotNull($reader->designatedAdministrator(
            'provider', $scope->value, 'support.communication', 'event', $occurredAt,
        ));

        DB::table('business_entities')->where('id', $scope->value)->update([
            'state' => 'Suspended', 'version' => 3,
            'lifecycle_operation_id' => CanonicalIdentifier::generate()->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'suspend isolated provider fixture',
            'lifecycle_effective_at' => CarbonImmutable::now('UTC'), 'updated_at' => CarbonImmutable::now('UTC'),
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertNull($reader->designatedAdministrator(
            'provider', $scope->value, 'support.communication', 'event', $occurredAt,
        ));
    }

    /** @return array{CanonicalIdentifier,CanonicalIdentifier,CarbonImmutable} */
    private function activeDesignatedAccount(string $context): array
    {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $createdAt = CarbonImmutable::now('UTC')->subMinutes(5);
        $activatedAt = CarbonImmutable::now('UTC')->subMinutes(3);
        $designatedAt = CarbonImmutable::now('UTC')->subMinute();
        $scope = CanonicalIdentifier::generate();
        $account = CanonicalIdentifier::generate();
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        $businessOperation = CanonicalIdentifier::generate();
        $accountOperation = CanonicalIdentifier::generate();

        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Synthetic designated scope', 'legal_form' => 'Company',
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Synthetic designated scope',
            'legal_identity_id' => $legal->value, 'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        DB::table('business_entities')->insert([
            'id' => $scope->value, 'kind' => $context, 'parent_organization_id' => null,
            'professional_identity_id' => $professional->value, 'state' => 'Draft', 'version' => 1,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        if ($context === 'organization') {
            DB::table('tenant_contexts')->insert([
                'id' => CanonicalIdentifier::generate()->value, 'organization_id' => $scope->value,
                'created_at' => $createdAt,
            ]);
            DB::table('service_provider_relationships')->insert([
                'organization_id' => $scope->value, 'provider_kind' => 'main', 'sub_portal_id' => null,
                'version' => 1, 'effective_at' => $createdAt,
            ]);
        }
        DB::table('business_entities')->where('id', $scope->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $businessOperation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate test scope',
            'lifecycle_effective_at' => $activatedAt, 'updated_at' => $activatedAt,
        ]);

        DB::table('user_masters')->insert([
            'id' => $account->value, 'email' => $account->value.'@example.test', 'email_verified' => true,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        $binding = ['user_id' => $account->value, 'created_at' => $createdAt];
        $binding[$context === 'provider' ? 'provider_id' : 'organization_id'] = $scope->value;
        DB::table($context === 'provider' ? 'provider_account_bindings' : 'customer_account_bindings')->insert($binding);
        DB::table('user_account_history')->insert([
            'operation_id' => $accountOperation->value, 'user_id' => $account->value,
            'prior_state' => 'Pending Verification', 'next_state' => 'Active', 'version' => 2,
            'actor_reference' => 'synthetic-test-owner', 'reason' => 'activate designated test account',
            'effective_at' => $activatedAt, 'recorded_at' => $activatedAt,
        ]);
        DB::table('user_masters')->where('id', $account->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $accountOperation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate designated test account',
            'lifecycle_at' => $activatedAt, 'updated_at' => $activatedAt,
        ]);
        DB::table('administrative_designations')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'context_kind' => $context === 'provider' ? 'provider' : 'customer',
            'business_id' => $scope->value, 'account_id' => $account->value,
            'version' => 1, 'created_at' => $designatedAt,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        return [$account, $scope, $designatedAt->addSeconds(5)];
    }

    private function activeAccountForScope(string $context, CanonicalIdentifier $scope): CanonicalIdentifier
    {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $createdAt = CarbonImmutable::now('UTC')->subMinutes(5);
        $activatedAt = CarbonImmutable::now('UTC')->subMinutes(3);
        $account = CanonicalIdentifier::generate();
        $operation = CanonicalIdentifier::generate();
        DB::table('user_masters')->insert([
            'id' => $account->value, 'email' => $account->value.'@example.test', 'email_verified' => true,
            'created_at' => $createdAt, 'updated_at' => $createdAt,
        ]);
        $binding = ['user_id' => $account->value, 'created_at' => $createdAt];
        $binding[$context === 'provider' ? 'provider_id' : 'organization_id'] = $scope->value;
        DB::table($context === 'provider' ? 'provider_account_bindings' : 'customer_account_bindings')->insert($binding);
        DB::table('user_account_history')->insert([
            'operation_id' => $operation->value, 'user_id' => $account->value,
            'prior_state' => 'Pending Verification', 'next_state' => 'Active', 'version' => 2,
            'actor_reference' => 'synthetic-test-owner', 'reason' => 'activate replacement test account',
            'effective_at' => $activatedAt, 'recorded_at' => $activatedAt,
        ]);
        DB::table('user_masters')->where('id', $account->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $operation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate replacement test account',
            'lifecycle_at' => $activatedAt, 'updated_at' => $activatedAt,
        ]);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        return $account;
    }
}
