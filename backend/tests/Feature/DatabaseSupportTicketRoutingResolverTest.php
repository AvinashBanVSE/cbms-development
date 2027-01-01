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
                $scope->value, $affected->value,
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
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $evidence = (new DatabaseSupportTicketRoutingResolver)->resolve($organization->value, $unit->value);

        self::assertSame($organization->value, $evidence->scopeReference);
        self::assertSame($unit->value, $evidence->affectedEntityReference);
        self::assertSame($provider->value, $evidence->providerReference);
        self::assertSame(3, $evidence->providerRelationshipVersion);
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
}
