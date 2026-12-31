<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\BusinessRelationships\BusinessMappingWriter;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessState;
use App\Domain\BusinessRelationships\BusinessMappingAction;
use App\Domain\BusinessRelationships\BusinessMappingActor;
use App\Domain\BusinessRelationships\BusinessMappingEndpoint;
use App\Domain\BusinessRelationships\BusinessMappingLifecyclePolicy;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class BusinessMappingPersistenceTest extends TestCase
{
    use DatabaseTransactions;

    private function id(): string
    {
        return CanonicalIdentifier::generate()->value;
    }

    private function organization(): string
    {
        $legal = $this->id();
        DB::table('business_legal_identities')->insert([
            'id' => $legal,
            'legal_name' => 'Mapping test legal identity',
            'legal_form' => 'Company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $professional = $this->id();
        DB::table('business_professional_identities')->insert([
            'id' => $professional,
            'trading_name' => 'Mapping test organization',
            'legal_identity_id' => $legal,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $organization = $this->id();
        DB::table('business_entities')->insert([
            'id' => $organization,
            'kind' => 'organization',
            'parent_organization_id' => null,
            'professional_identity_id' => $professional,
            'state' => 'Draft',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('tenant_contexts')->insert([
            'id' => $this->id(),
            'organization_id' => $organization,
            'created_at' => now(),
        ]);
        DB::table('service_provider_relationships')->insert([
            'organization_id' => $organization,
            'provider_kind' => 'main',
            'sub_portal_id' => null,
            'version' => 1,
            'effective_at' => now(),
        ]);

        return $organization;
    }

    private function unit(string $kind, string $parent): string
    {
        $professional = $this->id();
        DB::table('business_professional_identities')->insert([
            'id' => $professional,
            'trading_name' => 'Mapping test '.$kind,
            'legal_identity_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $business = $this->id();
        DB::table('business_entities')->insert([
            'id' => $business,
            'kind' => $kind,
            'parent_organization_id' => $parent,
            'professional_identity_id' => $professional,
            'state' => 'Draft',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $business;
    }

    private function activateUnit(string $business): void
    {
        DB::table('business_entities')->where('id', $business)->update([
            'state' => 'Active',
            'version' => 2,
            'lifecycle_operation_id' => $this->id(),
            'lifecycle_actor' => 'test:authorized-lifecycle-actor',
            'lifecycle_reason' => 'Mapping fixture activation',
            'lifecycle_effective_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** @return array{string, string} */
    private function activePair(): array
    {
        $parent = $this->organization();
        $distributor = $this->unit('distributor', $parent);
        $shop = $this->unit('shop', $parent);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->activateUnit($distributor);
        $this->activateUnit($shop);

        return [$distributor, $shop];
    }

    private function insertMapping(string $distributor, string $shop, string $initiator, string $recipient): string
    {
        $mapping = $this->id();
        DB::table('business_mappings')->insert([
            'id' => $mapping,
            'distributor_id' => $distributor,
            'shop_id' => $shop,
            'initiator_id' => $initiator,
            'recipient_id' => $recipient,
            'state' => 'Pending',
            'expires_at' => now()->addDays(7),
            'version' => 1,
            'lifecycle_operation_id' => $this->id(),
            'lifecycle_actor' => 'test:authorized-initiator',
            'lifecycle_reason' => 'Authorized mapping request',
            'lifecycle_effective_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $mapping;
    }

    public function test_mapping_insert_and_recipient_activation_append_exact_history(): void
    {
        [$distributor, $shop] = $this->activePair();
        $mapping = $this->insertMapping($distributor, $shop, $distributor, $shop);
        self::assertSame(1, DB::table('business_mapping_history')->where('mapping_id', $mapping)->count());
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $mappingRow = DB::table('business_mappings')->where('id', $mapping)->first();
        $initialHistory = DB::table('business_mapping_history')->where('mapping_id', $mapping)->first();
        self::assertNotNull($mappingRow);
        self::assertNotNull($initialHistory);
        self::assertSame($mappingRow->lifecycle_operation_id, $initialHistory->operation_id);
        self::assertSame($mapping, $initialHistory->mapping_id);
        self::assertSame(1, $initialHistory->version);
        self::assertNull($initialHistory->prior_state);
        self::assertSame('Pending', $initialHistory->next_state);

        DB::table('business_mappings')->where('id', $mapping)->update([
            'state' => 'Active',
            'version' => 2,
            'lifecycle_operation_id' => $this->id(),
            'lifecycle_actor' => 'test:authorized-recipient',
            'lifecycle_reason' => 'Recipient accepted',
            'lifecycle_effective_at' => now(),
            'updated_at' => now(),
        ]);

        self::assertSame('Active', DB::table('business_mappings')->where('id', $mapping)->value('state'));
        self::assertSame(2, DB::table('business_mapping_history')->where('mapping_id', $mapping)->count());
        self::assertSame(['Pending', 'Active'], DB::table('business_mapping_history')->where('mapping_id', $mapping)
            ->orderBy('version')->pluck('next_state')->all());
    }

    public function test_transaction_bound_writer_commits_policy_plans_and_history_as_one_operation(): void
    {
        [$distributorId, $shopId] = $this->activePair();
        $distributor = new BusinessMappingEndpoint(
            CanonicalIdentifier::fromString($distributorId),
            BusinessKind::Distributor,
            BusinessState::Active,
            true,
            2,
        );
        $shop = new BusinessMappingEndpoint(
            CanonicalIdentifier::fromString($shopId),
            BusinessKind::Shop,
            BusinessState::Active,
            true,
            2,
        );
        $now = new DateTimeImmutable('now');
        $creation = BusinessMappingLifecyclePolicy::initiate(
            $distributor,
            $shop,
            [],
            $now,
            $now->modify('+7 days'),
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            'test:authorized-initiator',
            'Authorized request',
        );
        $writer = new BusinessMappingWriter;
        DB::transaction(fn () => $writer->create($creation));
        $accepted = BusinessMappingLifecyclePolicy::decide(
            $creation->mapping,
            BusinessMappingAction::Accept,
            BusinessMappingActor::business($shop->id, 'test:authorized-recipient'),
            $distributor,
            $shop,
            $now->modify('+1 second'),
            CanonicalIdentifier::generate(),
            'Recipient accepted',
        );
        DB::transaction(fn () => $writer->transition($accepted));

        self::assertSame('Active', DB::table('business_mappings')->where('id', $creation->mapping->id->value)->value('state'));
        self::assertSame(2, DB::table('business_mapping_history')->where('mapping_id', $creation->mapping->id->value)->count());
        self::assertNull(DB::table('business_mappings')->where('id', $creation->mapping->id->value)
            ->value('parent_causation_operation_id'));
        self::assertNull(DB::table('business_mapping_history')->where('mapping_id', $creation->mapping->id->value)
            ->orderByDesc('version')->value('parent_causation_operation_id'));
    }

    public function test_mapping_creation_and_initial_history_roll_back_together(): void
    {
        [$distributor, $shop] = $this->activePair();
        $mapping = $this->id();

        try {
            DB::transaction(function () use ($distributor, $shop, $mapping): void {
                DB::table('business_mappings')->insert([
                    'id' => $mapping,
                    'distributor_id' => $distributor,
                    'shop_id' => $shop,
                    'initiator_id' => $distributor,
                    'recipient_id' => $shop,
                    'state' => 'Pending',
                    'expires_at' => now()->addDays(7),
                    'version' => 1,
                    'lifecycle_operation_id' => $this->id(),
                    'lifecycle_actor' => 'test:authorized-initiator',
                    'lifecycle_reason' => 'Authorized mapping request',
                    'lifecycle_effective_at' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                throw new RuntimeException('Simulated failure after mapping history trigger.');
            });
            self::fail('The simulated transaction failure was swallowed.');
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated failure after mapping history trigger.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('business_mappings')->where('id', $mapping)->count());
        self::assertSame(0, DB::table('business_mapping_history')->where('mapping_id', $mapping)->count());
    }

    public function test_opposite_request_direction_cannot_bypass_live_pair_uniqueness(): void
    {
        [$distributor, $shop] = $this->activePair();
        $this->insertMapping($distributor, $shop, $distributor, $shop);

        try {
            DB::transaction(fn () => $this->insertMapping($distributor, $shop, $shop, $distributor));
            self::fail('Opposite-direction duplicate mapping request passed.');
        } catch (QueryException) {
            self::assertSame(1, DB::table('business_mappings')->where('distributor_id', $distributor)
                ->where('shop_id', $shop)->count());
        }
    }

    public function test_database_rejects_inactive_acceptance_and_history_mutation(): void
    {
        $parent = $this->organization();
        $distributor = $this->unit('distributor', $parent);
        $shop = $this->unit('shop', $parent);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->activateUnit($distributor);
        $mapping = $this->insertMapping($distributor, $shop, $distributor, $shop);

        try {
            DB::transaction(fn () => DB::table('business_mappings')->where('id', $mapping)->update([
                'state' => 'Active',
                'version' => 2,
                'lifecycle_operation_id' => $this->id(),
                'lifecycle_actor' => 'test:recipient',
                'lifecycle_reason' => 'Must fail while Shop is inactive',
                'lifecycle_effective_at' => now(),
                'updated_at' => now(),
            ]));
            self::fail('Inactive endpoint was allowed to activate a mapping.');
        } catch (QueryException) {
            self::assertSame('Pending', DB::table('business_mappings')->where('id', $mapping)->value('state'));
        }

        try {
            DB::transaction(fn () => DB::table('business_mapping_history')->where('mapping_id', $mapping)->delete());
            self::fail('Mapping history was mutable.');
        } catch (QueryException) {
            self::assertSame(1, DB::table('business_mapping_history')->where('mapping_id', $mapping)->count());
        }

        try {
            DB::transaction(fn () => DB::table('business_mapping_history')->where('mapping_id', $mapping)
                ->update(['reason' => 'Attempt to rewrite immutable history']));
            self::fail('Mapping history was updated.');
        } catch (QueryException) {
            self::assertSame(1, DB::table('business_mapping_history')->where('mapping_id', $mapping)->count());
            self::assertSame('Authorized mapping request', DB::table('business_mapping_history')
                ->where('mapping_id', $mapping)->value('reason'));
        }

        try {
            DB::transaction(fn () => DB::statement('TRUNCATE business_mapping_history'));
            self::fail('Mapping history was truncated.');
        } catch (QueryException) {
            self::assertSame(1, DB::table('business_mapping_history')->where('mapping_id', $mapping)->count());
        }
    }

    public function test_mapping_tables_are_default_deny_for_non_owner_runtime_roles(): void
    {
        $tables = ['business_mappings', 'business_mapping_history'];
        self::assertSame(2, DB::table('pg_class')->whereIn('relname', $tables)->where('relrowsecurity', true)->count());
        self::assertSame(0, DB::table('pg_policies')->whereIn('tablename', $tables)->count());
    }
}
