<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Support\DatabaseSupportTicketRoutingResolver;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class DatabaseSupportTicketRoutingResolverTest extends TestCase
{
    use DatabaseTransactions;

    public function test_unknown_or_unrelated_business_scope_is_rejected_without_route_evidence(): void
    {
        $scope = CanonicalIdentifier::generate();
        $affected = CanonicalIdentifier::generate();

        try {
            DB::transaction(fn () => (new DatabaseSupportTicketRoutingResolver)->resolve(
                $scope->value, $scope->value, $scope->value, $affected->value,
            ));
            self::fail('Unknown business entities produced Support routing evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket routing evidence is unavailable.', $exception->getMessage());
        }
    }

    public function test_active_unit_routes_to_its_organization_current_provider_with_generation(): void
    {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $provider = $this->entity('provider');
        $organization = $this->entity('organization');
        $createdAt = CarbonImmutable::now('UTC')->subMinutes(5);
        DB::table('tenant_contexts')->insert([
            'id' => CanonicalIdentifier::generate()->value,
            'organization_id' => $organization->value,
            'created_at' => $createdAt,
        ]);
        DB::table('service_provider_relationships')->insert([
            'organization_id' => $organization->value,
            'provider_kind' => 'sub',
            'sub_portal_id' => $provider->value,
            'version' => 3,
            'effective_at' => CarbonImmutable::now('UTC')->subMinute(),
        ]);
        $this->activate($provider, 'activate support provider fixture');
        $this->activate($organization, 'activate support organization fixture');
        $unit = $this->entity('shop', $organization->value);
        $this->activate($unit, 'activate support unit fixture');
        $requester = $this->activeCustomerAccount($organization, $unit);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $evidence = (new DatabaseSupportTicketRoutingResolver)->resolve(
            $requester->value, $organization->value, $unit->value, $unit->value,
        );

        self::assertSame($requester->value, $evidence->requesterReference);
        self::assertStringStartsWith('notification-eligibility.sha256:',
            $evidence->requesterEligibilityEvidenceReference);
        self::assertSame($organization->value, $evidence->accountContextReference);
        self::assertSame($unit->value, $evidence->scopeReference);
        self::assertSame($unit->value, $evidence->affectedEntityReference);
        self::assertSame($provider->value, $evidence->providerReference);
        self::assertSame(3, $evidence->providerRelationshipVersion);
        self::assertSame(\App\Application\Support\SupportTicketContext::Customer, $evidence->ticketContext);

        try {
            (new DatabaseSupportTicketRoutingResolver)->resolve(
                $requester->value, $organization->value, $organization->value, $unit->value,
            );
            self::fail('A unit ticket accepted the Organization as its record scope.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket routing evidence is unavailable.', $exception->getMessage());
        }
    }

    public function test_provider_own_ticket_routes_to_installed_main_portal_without_fabricated_relationship_version(): void
    {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $provider = $this->entity('provider');
        $this->activate($provider, 'activate provider ticket requester fixture');
        $requester = $this->activeProviderAccount($provider);
        $mainPortal = $this->installedMainPortal();

        $evidence = (new DatabaseSupportTicketRoutingResolver)->resolve(
            $requester->value, $provider->value, $provider->value, $provider->value,
        );

        self::assertSame($requester->value, $evidence->requesterReference);
        self::assertStringStartsWith('notification-eligibility.sha256:',
            $evidence->requesterEligibilityEvidenceReference);
        self::assertSame($provider->value, $evidence->accountContextReference);
        self::assertSame($provider->value, $evidence->scopeReference);
        self::assertSame($provider->value, $evidence->affectedEntityReference);
        self::assertSame($provider->value, $evidence->originalProviderReference);
        self::assertSame($mainPortal->value, $evidence->providerReference);
        self::assertNull($evidence->providerRelationshipVersion);
        self::assertSame(\App\Application\Support\SupportTicketContext::Provider, $evidence->ticketContext);

        try {
            (new DatabaseSupportTicketRoutingResolver)->resolve(
                $requester->value, $provider->value, CanonicalIdentifier::generate()->value, $provider->value,
            );
            self::fail('A provider ticket accepted a caller-selected unrelated scope.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket routing evidence is unavailable.', $exception->getMessage());
        }
    }

    public function test_platform_internal_ticket_requires_current_main_portal_account_and_exact_portal_scope(): void
    {
        DB::statement('SET CONSTRAINTS ALL DEFERRED');
        $mainPortal = $this->installedMainPortal();
        $requester = $this->activeMainPortalAccount($mainPortal);

        $evidence = (new DatabaseSupportTicketRoutingResolver)->resolve(
            $requester->value, $mainPortal->value, $mainPortal->value, $mainPortal->value,
        );

        self::assertSame($requester->value, $evidence->requesterReference);
        self::assertStringStartsWith('notification-eligibility.sha256:',
            $evidence->requesterEligibilityEvidenceReference);
        self::assertSame($mainPortal->value, $evidence->accountContextReference);
        self::assertSame($mainPortal->value, $evidence->scopeReference);
        self::assertSame($mainPortal->value, $evidence->affectedEntityReference);
        self::assertSame($mainPortal->value, $evidence->originalProviderReference);
        self::assertSame($mainPortal->value, $evidence->providerReference);
        self::assertNull($evidence->providerRelationshipVersion);
        self::assertSame(\App\Application\Support\SupportTicketContext::PlatformInternal, $evidence->ticketContext);

        try {
            (new DatabaseSupportTicketRoutingResolver)->resolve(
                $requester->value, $mainPortal->value, CanonicalIdentifier::generate()->value, $mainPortal->value,
            );
            self::fail('A platform-internal ticket accepted a caller-selected unrelated scope.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support ticket routing evidence is unavailable.', $exception->getMessage());
        }
    }

    private function entity(string $kind, ?string $parent = null): CanonicalIdentifier
    {
        $id = CanonicalIdentifier::generate();
        $legal = CanonicalIdentifier::generate();
        $professional = CanonicalIdentifier::generate();
        DB::table('business_legal_identities')->insert([
            'id' => $legal->value, 'legal_name' => 'Synthetic routing '.$kind, 'legal_form' => 'Company',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_professional_identities')->insert([
            'id' => $professional->value, 'trading_name' => 'Synthetic routing '.$kind,
            'legal_identity_id' => $legal->value, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('business_entities')->insert([
            'id' => $id->value, 'kind' => $kind, 'parent_organization_id' => $parent,
            'professional_identity_id' => $professional->value, 'state' => 'Draft', 'version' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function activate(CanonicalIdentifier $entity, string $reason): void
    {
        DB::table('business_entities')->where('id', $entity->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => CanonicalIdentifier::generate()->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => $reason,
            'lifecycle_effective_at' => CarbonImmutable::now('UTC'), 'updated_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    private function activeCustomerAccount(
        CanonicalIdentifier $organization,
        CanonicalIdentifier $unit,
    ): CanonicalIdentifier {
        $requester = CanonicalIdentifier::generate();
        $operation = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now('UTC');
        DB::table('user_masters')->insert([
            'id' => $requester->value, 'email' => $requester->value.'@example.test',
            'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('customer_account_bindings')->insert([
            'user_id' => $requester->value, 'organization_id' => $organization->value, 'created_at' => $now,
        ]);
        DB::table('user_account_history')->insert([
            'operation_id' => $operation->value, 'user_id' => $requester->value,
            'prior_state' => 'Pending Verification', 'next_state' => 'Active', 'version' => 2,
            'actor_reference' => 'synthetic-test-owner', 'reason' => 'activate routing requester fixture',
            'effective_at' => $now, 'recorded_at' => $now,
        ]);
        DB::table('user_masters')->where('id', $requester->value)->update([
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $operation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate routing requester fixture',
            'lifecycle_at' => $now, 'updated_at' => $now,
        ]);
        $association = CanonicalIdentifier::generate();
        DB::table('user_business_associations')->insert([
            'id' => $association->value, 'user_id' => $requester->value, 'unit_id' => $unit->value,
            'created_at' => $now,
        ]);
        DB::table('user_business_association_history')->insert([
            'association_id' => $association->value, 'version' => 1, 'action' => 'establish',
            'actor_id' => $requester->value, 'actor_context_id' => $organization->value,
            'reason' => 'establish routing requester unit membership fixture', 'recorded_at' => $now,
        ]);

        return $requester;
    }

    private function activeProviderAccount(CanonicalIdentifier $provider): CanonicalIdentifier
    {
        $requester = CanonicalIdentifier::generate();
        $operation = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now('UTC');
        DB::table('user_masters')->insert([
            'id' => $requester->value, 'email' => $requester->value.'@example.test',
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $operation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate provider requester fixture',
            'lifecycle_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('provider_account_bindings')->insert([
            'user_id' => $requester->value, 'provider_id' => $provider->value, 'created_at' => $now,
        ]);
        DB::table('user_account_history')->insert([
            'operation_id' => $operation->value, 'user_id' => $requester->value,
            'prior_state' => 'Pending Verification', 'next_state' => 'Active', 'version' => 2,
            'actor_reference' => 'synthetic-test-owner', 'reason' => 'activate provider requester fixture',
            'effective_at' => $now, 'recorded_at' => $now,
        ]);

        return $requester;
    }

    private function activeMainPortalAccount(CanonicalIdentifier $portal): CanonicalIdentifier
    {
        $requester = CanonicalIdentifier::generate();
        $operation = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now('UTC');
        DB::table('user_masters')->insert([
            'id' => $requester->value, 'email' => $requester->value.'@example.test',
            'state' => 'Active', 'version' => 2, 'lifecycle_operation_id' => $operation->value,
            'lifecycle_actor' => 'synthetic-test-owner', 'lifecycle_reason' => 'activate Main Portal requester fixture',
            'lifecycle_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('main_account_bindings')->insert([
            'user_id' => $requester->value, 'portal_id' => $portal->value, 'created_at' => $now,
        ]);
        DB::table('user_account_history')->insert([
            'operation_id' => $operation->value, 'user_id' => $requester->value,
            'prior_state' => 'Pending Verification', 'next_state' => 'Active', 'version' => 2,
            'actor_reference' => 'synthetic-test-owner', 'reason' => 'activate Main Portal requester fixture',
            'effective_at' => $now, 'recorded_at' => $now,
        ]);

        return $requester;
    }

    private function installedMainPortal(): CanonicalIdentifier
    {
        $portal = CanonicalIdentifier::generate();
        $target = CanonicalIdentifier::generate();
        $ownership = CanonicalIdentifier::generate();
        $owner = CanonicalIdentifier::generate();
        $now = CarbonImmutable::now('UTC');
        DB::table('installation_controls')->insert([
            'target_id' => $target->value, 'state' => 'installed', 'generation' => 1,
            'operator_reference' => 'fixture:SupportRouting', 'blocked_until' => null,
            'installed_at' => $now, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('owner_masters')->insert([
            'id' => $owner->value, 'owner_type' => 'individual', 'official_name' => 'Synthetic Support Owner',
            'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('ownership_sets')->insert([
            'id' => $ownership->value, 'business_type' => 'main', 'business_id' => $portal->value,
            'version' => 1, 'created_at' => $now, 'updated_at' => $now,
        ]);
        DB::table('ownership_links')->insert([
            'id' => CanonicalIdentifier::generate()->value, 'set_id' => $ownership->value,
            'owner_id' => $owner->value, 'created_at' => $now,
        ]);
        DB::table('main_portal_identity')->insert([
            'slot' => 1, 'id' => $portal->value, 'target_id' => $target->value,
            'ownership_set_id' => $ownership->value, 'legal_name' => 'Synthetic Support Portal',
            'legal_form' => 'test_fixture', 'created_at' => $now,
        ]);

        return $portal;
    }
}
