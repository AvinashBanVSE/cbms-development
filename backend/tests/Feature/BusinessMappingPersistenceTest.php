<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityScope;
use App\Application\BusinessIdentity\BusinessLifecycleCascadeWriter;
use App\Application\BusinessIdentity\BusinessLifecycleClosureWriter;
use App\Application\BusinessIdentity\BusinessLifecycleOrganizationClosureWriter;
use App\Application\BusinessIdentity\BusinessLifecycleProviderWriter;
use App\Application\BusinessIdentity\BusinessLifecycleRestorationWriter;
use App\Application\BusinessRelationships\BusinessMappingWriter;
use App\Application\BusinessRelationships\PendingBusinessMappingExpiry;
use App\Domain\BusinessIdentity\BusinessClosureReadinessEvidence;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessLifecycleCascade;
use App\Domain\BusinessIdentity\BusinessLifecycleEntityVersion;
use App\Domain\BusinessIdentity\BusinessLifecycleOrganizationClosurePlan;
use App\Domain\BusinessIdentity\BusinessLifecycleProviderPolicy;
use App\Domain\BusinessIdentity\BusinessLifecycleRestorationPlan;
use App\Domain\BusinessIdentity\BusinessState;
use App\Domain\BusinessRelationships\BusinessMappingAction;
use App\Domain\BusinessRelationships\BusinessMappingActor;
use App\Domain\BusinessRelationships\BusinessMappingEndpoint;
use App\Domain\BusinessRelationships\BusinessMappingLifecyclePolicy;
use App\Domain\BusinessRelationships\BusinessMappingPair;
use App\Domain\BusinessRelationships\BusinessMappingRecord;
use App\Domain\BusinessRelationships\BusinessMappingState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

final class BusinessMappingPersistenceTest extends TestCase
{
    use DatabaseTransactions;

    private function id(): string
    {
        return CanonicalIdentifier::generate()->value;
    }

    private function closureReadinessEvidence(
        string $businessId,
        string $operationId,
        int $expectedVersion,
        DateTimeImmutable $effectiveAt,
        ?string $approvalReference = null,
    ): BusinessClosureReadinessEvidence {
        return new BusinessClosureReadinessEvidence(
            CanonicalIdentifier::fromString($businessId),
            CanonicalIdentifier::fromString($operationId),
            $expectedVersion,
            $effectiveAt,
            true, true, true, true, true, true, true, true, true,
            'evidence:business-closure-readiness',
            $approvalReference,
        );
    }

    private function organization(?string $provider = null): string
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
            'provider_kind' => $provider === null ? 'main' : 'sub',
            'sub_portal_id' => $provider,
            'version' => 1,
            'effective_at' => now(),
        ]);

        return $organization;
    }

    private function provider(): string
    {
        $legal = $this->id();
        DB::table('business_legal_identities')->insert([
            'id' => $legal,
            'legal_name' => 'Mapping test provider identity',
            'legal_form' => 'Company',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $professional = $this->id();
        DB::table('business_professional_identities')->insert([
            'id' => $professional,
            'trading_name' => 'Mapping test provider',
            'legal_identity_id' => $legal,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $provider = $this->id();
        DB::table('business_entities')->insert([
            'id' => $provider,
            'kind' => 'provider',
            'parent_organization_id' => null,
            'professional_identity_id' => $professional,
            'state' => 'Draft',
            'version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('business_entities')->where('id', $provider)->update([
            'state' => 'Active',
            'version' => 2,
            'lifecycle_operation_id' => $this->id(),
            'lifecycle_actor' => 'test:authorized-lifecycle-actor',
            'lifecycle_reason' => 'Mapping fixture Provider activation',
            'lifecycle_effective_at' => now(),
            'updated_at' => now(),
        ]);

        return $provider;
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

    private function activateOrganization(string $organization): void
    {
        DB::table('business_entities')->where('id', $organization)->update([
            'state' => 'Active',
            'version' => 2,
            'lifecycle_operation_id' => $this->id(),
            'lifecycle_actor' => 'test:authorized-lifecycle-actor',
            'lifecycle_reason' => 'Mapping fixture Organization activation',
            'lifecycle_effective_at' => now(),
            'updated_at' => now(),
        ]);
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
        $this->activateOrganization($parent);
        $distributor = $this->unit('distributor', $parent);
        $shop = $this->unit('shop', $parent);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->activateUnit($distributor);
        $this->activateUnit($shop);

        return [$distributor, $shop];
    }

    private function insertMapping(
        string $distributor,
        string $shop,
        string $initiator,
        string $recipient,
        ?DateTimeImmutable $expiresAt = null,
    ): string {
        $mapping = $this->id();
        DB::table('business_mappings')->insert([
            'id' => $mapping,
            'distributor_id' => $distributor,
            'shop_id' => $shop,
            'initiator_id' => $initiator,
            'recipient_id' => $recipient,
            'state' => 'Pending',
            'expires_at' => $expiresAt ?? now()->addDays(7),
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
        self::assertIsString($initialHistory->snapshot);
        $initialSnapshot = json_decode($initialHistory->snapshot, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($initialSnapshot);
        self::assertSame([
            'distributor_id' => $distributor,
            'shop_id' => $shop,
            'initiator_id' => $distributor,
            'recipient_id' => $shop,
            'state' => 'Pending',
            'version' => 1,
        ], array_intersect_key($initialSnapshot, array_flip([
            'distributor_id', 'shop_id', 'initiator_id', 'recipient_id', 'state', 'version',
        ])));
        self::assertArrayHasKey('expires_at', $initialSnapshot);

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

    public function test_pending_mapping_expiry_is_bounded_idempotent_and_preserves_history(): void
    {
        [$distributor, $shop] = $this->activePair();
        $expired = $this->insertMapping($distributor, $shop, $distributor, $shop,
            new DateTimeImmutable('+1 second'));

        [$nextDistributor, $nextShop] = $this->activePair();
        $notDue = $this->insertMapping($nextDistributor, $nextShop, $nextShop, $nextDistributor);
        usleep(1_100_000);

        $expiry = new PendingBusinessMappingExpiry;
        self::assertSame(1, $expiry->expireDue(1));
        self::assertSame(0, $expiry->expireDue(1));
        $this->assertDatabaseHas('business_mappings', [
            'id' => $expired, 'state' => 'Expired', 'version' => 2,
            'lifecycle_actor' => 'system:business-mapping-expiry',
        ]);
        $this->assertDatabaseHas('business_mappings', ['id' => $notDue, 'state' => 'Pending', 'version' => 1]);
        $history = DB::table('business_mapping_history')->where('mapping_id', $expired)->orderBy('version')->get();
        self::assertCount(2, $history);
        self::assertSame(['Pending', 'Expired'], $history->pluck('next_state')->all());
        self::assertSame(2, $history[1]->version);
        self::assertSame('system:business-mapping-expiry', $history[1]->actor_reference);
        $snapshotJson = $history[1]->snapshot;
        self::assertIsString($snapshotJson);
        $snapshot = json_decode($snapshotJson, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($snapshot);
        self::assertSame('Expired', $snapshot['state'] ?? null);
    }

    public function test_pending_mapping_expiry_has_an_index_for_due_time_batch_selection(): void
    {
        $index = DB::selectOne("SELECT indexdef FROM pg_indexes
            WHERE schemaname = current_schema()
              AND tablename = 'business_mappings'
              AND indexname = 'e08d_business_mapping_expiry_batch'");

        $indexDefinition = $index instanceof \stdClass ? ($index->indexdef ?? null) : null;
        self::assertIsString($indexDefinition);
        self::assertStringContainsString('(state, expires_at, id)', $indexDefinition);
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
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated failure after mapping history trigger.', $exception->getMessage());
        }

        self::assertSame(0, DB::table('business_mappings')->where('id', $mapping)->count());
        self::assertSame(0, DB::table('business_mapping_history')->where('mapping_id', $mapping)->count());
    }

    public function test_parent_cascade_persists_one_exact_snapshot_and_all_child_and_mapping_effects(): void
    {
        $parentId = $this->organization();
        $this->activateOrganization($parentId);
        $distributorId = $this->unit('distributor', $parentId);
        $shopId = $this->unit('shop', $parentId);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->activateUnit($distributorId);
        $this->activateUnit($shopId);
        $mappingId = $this->insertMapping($distributorId, $shopId, $distributorId, $shopId);
        $mappingOperationId = $this->id();
        DB::table('business_mappings')->where('id', $mappingId)->update([
            'state' => 'Active',
            'version' => 2,
            'lifecycle_operation_id' => $mappingOperationId,
            'lifecycle_actor' => 'test:authorized-recipient',
            'lifecycle_reason' => 'Recipient accepted',
            'lifecycle_effective_at' => now(),
            'updated_at' => now(),
        ]);

        $parent = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($parentId),
            BusinessKind::Organization,
            BusinessState::Active,
            2,
        );
        $children = [
            new BusinessLifecycleEntityVersion(CanonicalIdentifier::fromString($distributorId), BusinessKind::Distributor,
                BusinessState::Active, 2, CanonicalIdentifier::fromString($parentId)),
            new BusinessLifecycleEntityVersion(CanonicalIdentifier::fromString($shopId), BusinessKind::Shop,
                BusinessState::Active, 2, CanonicalIdentifier::fromString($parentId)),
        ];
        $mappingRow = DB::table('business_mappings')->where('id', $mappingId)->first();
        self::assertNotNull($mappingRow);
        self::assertIsString($mappingRow->expires_at);
        $mapping = new BusinessMappingRecord(
            CanonicalIdentifier::fromString($mappingId),
            BusinessMappingPair::from(CanonicalIdentifier::fromString($distributorId), BusinessKind::Distributor,
                CanonicalIdentifier::fromString($shopId), BusinessKind::Shop),
            CanonicalIdentifier::fromString($distributorId),
            CanonicalIdentifier::fromString($shopId),
            BusinessMappingState::Active,
            new DateTimeImmutable($mappingRow->expires_at),
            2,
            CanonicalIdentifier::fromString($mappingOperationId),
        );
        $plan = BusinessLifecycleCascade::restrictChildren(
            $parent,
            $children,
            BusinessState::Deactivated,
            CanonicalIdentifier::generate(),
            'test:authorized-lifecycle-actor',
            'Authorized parent deactivation',
            'test:approved-operation',
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
            [$mapping],
        );

        DB::transaction(fn () => (new BusinessLifecycleCascadeWriter(new BusinessMappingWriter))->apply($plan));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertSame('Deactivated', DB::table('business_entities')->where('id', $parentId)->value('state'));
        self::assertSame(['Deactivated', 'Deactivated'], DB::table('business_entities')->whereIn('id', [$distributorId, $shopId])
            ->orderBy('id')->pluck('state')->all());
        self::assertSame('Deactivated', DB::table('business_mappings')->where('id', $mappingId)->value('state'));
        self::assertSame(1, DB::table('business_lifecycle_cascade_snapshots')->where('operation_id', $plan->snapshot->operationId->value)->count());
        self::assertSame(2, DB::table('business_lifecycle_cascade_children')->where('operation_id', $plan->snapshot->operationId->value)->count());
        self::assertSame(1, DB::table('business_lifecycle_cascade_mappings')->where('operation_id', $plan->snapshot->operationId->value)->count());
        self::assertSame($plan->snapshot->snapshotId->value, DB::table('business_lifecycle_history')
            ->where('operation_id', $plan->snapshot->operationId->value)->value('snapshot_id'));
        self::assertSame($plan->snapshot->snapshotId->value, DB::table('business_lifecycle_history')
            ->where('business_id', $distributorId)->where('parent_causation_operation_id', $plan->snapshot->operationId->value)
            ->value('snapshot_id'));
        self::assertSame($plan->snapshot->operationId->value, DB::table('business_mapping_history')->where('mapping_id', $mappingId)
            ->orderByDesc('version')->value('parent_causation_operation_id'));

        try {
            DB::transaction(fn () => DB::table('business_lifecycle_cascade_snapshots')
                ->where('operation_id', $plan->snapshot->operationId->value)->update(['reason' => 'Rewrite snapshot']));
            self::fail('Lifecycle snapshot was mutable.');
        } catch (QueryException) {
            self::assertSame('Authorized parent deactivation', DB::table('business_lifecycle_cascade_snapshots')
                ->where('operation_id', $plan->snapshot->operationId->value)->value('reason'));
        }

        $restoredParent = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($parentId), BusinessKind::Organization, BusinessState::Deactivated,
            3, null, $plan->snapshot->operationId,
        );
        $restoredChildren = [
            new BusinessLifecycleEntityVersion(CanonicalIdentifier::fromString($distributorId), BusinessKind::Distributor,
                BusinessState::Deactivated, 3, CanonicalIdentifier::fromString($parentId),
                $plan->snapshot->children[0]->appliedOperationId, $plan->snapshot->operationId),
            new BusinessLifecycleEntityVersion(CanonicalIdentifier::fromString($shopId), BusinessKind::Shop,
                BusinessState::Deactivated, 3, CanonicalIdentifier::fromString($parentId),
                $plan->snapshot->children[1]->appliedOperationId, $plan->snapshot->operationId),
        ];
        $deactivatedMapping = new BusinessMappingRecord(
            CanonicalIdentifier::fromString($mappingId), $mapping->pair, $mapping->initiatorId, $mapping->recipientId,
            BusinessMappingState::Deactivated, $mapping->expiresAt, 3, $plan->snapshot->mappings[0]->appliedOperationId,
            $plan->snapshot->operationId,
        );
        $restoration = BusinessLifecycleCascade::restoreChildren(
            $restoredParent,
            $restoredChildren,
            $plan->snapshot,
            CanonicalIdentifier::generate(),
            [$deactivatedMapping],
            [
                new BusinessMappingEndpoint(CanonicalIdentifier::fromString($distributorId), BusinessKind::Distributor,
                    BusinessState::Deactivated, true, 3),
                new BusinessMappingEndpoint(CanonicalIdentifier::fromString($shopId), BusinessKind::Shop,
                    BusinessState::Deactivated, true, 3),
            ],
            'test:authorized-lifecycle-actor',
            'Authorized exact lifecycle restoration',
            new DateTimeImmutable('2026-12-31T13:00:00Z'),
            'test:approved-restoration',
        );
        try {
            DB::transaction(function () use ($restoration): void {
                (new BusinessLifecycleRestorationWriter(new BusinessMappingWriter))->apply($restoration);
                throw new RuntimeException('Simulated failure after parent restoration.');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated failure after parent restoration.', $exception->getMessage());
        }
        self::assertSame('Deactivated', DB::table('business_entities')->where('id', $parentId)->value('state'));
        self::assertSame('Deactivated', DB::table('business_mappings')->where('id', $mappingId)->value('state'));
        self::assertSame(0, DB::table('business_lifecycle_cascade_restorations')
            ->where('restore_operation_id', $restoration->parentTransition->operationId->value)->count());

        $incompleteRestoration = new BusinessLifecycleRestorationPlan(
            $restoration->snapshot,
            $restoration->parentTransition,
            [],
            $restoration->snapshot->children,
            [],
            $restoration->snapshot->mappings,
            $restoration->actorReference,
            $restoration->reason,
            $restoration->approvalReference,
            $restoration->effectiveAt,
        );
        try {
            DB::transaction(fn () => (new BusinessLifecycleRestorationWriter(new BusinessMappingWriter))->apply($incompleteRestoration));
            self::fail('Restoration omitted children that still matched the original cascade.');
        } catch (InvalidArgumentException) {
            self::assertSame('Deactivated', DB::table('business_entities')->where('id', $parentId)->value('state'));
            self::assertSame(0, DB::table('business_lifecycle_cascade_restorations')
                ->where('restore_operation_id', $restoration->parentTransition->operationId->value)->count());
        }

        $omittedMappingRestoration = new BusinessLifecycleRestorationPlan(
            $restoration->snapshot,
            $restoration->parentTransition,
            $restoration->transitions,
            $restoration->preservedEntries,
            [],
            $restoration->snapshot->mappings,
            $restoration->actorReference,
            $restoration->reason,
            $restoration->approvalReference,
            $restoration->effectiveAt,
        );
        try {
            DB::transaction(fn () => (new BusinessLifecycleRestorationWriter(new BusinessMappingWriter))->apply($omittedMappingRestoration));
            self::fail('Restoration omitted a Mapping that still matched the original cascade.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame(
                'Restoration omits a Mapping that still matches its cascade transition.',
                $exception->getMessage(),
            );
            self::assertSame('Deactivated', DB::table('business_entities')->where('id', $parentId)->value('state'));
            self::assertSame('Deactivated', DB::table('business_mappings')->where('id', $mappingId)->value('state'));
            self::assertSame(0, DB::table('business_lifecycle_cascade_restorations')
                ->where('restore_operation_id', $restoration->parentTransition->operationId->value)->count());
        }

        DB::transaction(fn () => (new BusinessLifecycleRestorationWriter(new BusinessMappingWriter))->apply($restoration));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertSame('Active', DB::table('business_entities')->where('id', $parentId)->value('state'));
        self::assertSame(['Active', 'Active'], DB::table('business_entities')->whereIn('id', [$distributorId, $shopId])
            ->orderBy('id')->pluck('state')->all());
        self::assertSame('Active', DB::table('business_mappings')->where('id', $mappingId)->value('state'));
        self::assertSame($plan->snapshot->snapshotId->value, DB::table('business_lifecycle_history')
            ->where('operation_id', $restoration->parentTransition->operationId->value)->value('snapshot_id'));
        self::assertSame(1, DB::table('business_lifecycle_cascade_restorations')
            ->where('restore_operation_id', $restoration->parentTransition->operationId->value)->count());
        try {
            DB::transaction(fn () => (new BusinessLifecycleRestorationWriter(new BusinessMappingWriter))->apply($restoration));
            self::fail('A stale restoration operation was accepted a second time.');
        } catch (InvalidArgumentException) {
            self::assertSame('Active', DB::table('business_entities')->where('id', $parentId)->value('state'));
            self::assertSame(1, DB::table('business_lifecycle_cascade_restorations')
                ->where('restore_operation_id', $restoration->parentTransition->operationId->value)->count());
        }
    }

    public function test_parent_cascade_rejects_an_incomplete_locked_child_set_before_writing_snapshot_or_state(): void
    {
        [$distributorId, $shopId] = $this->activePair();
        $parentId = DB::table('business_entities')->where('id', $distributorId)->value('parent_organization_id');
        self::assertIsString($parentId);
        $parent = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($parentId), BusinessKind::Organization, BusinessState::Active, 2,
        );
        $distributor = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($distributorId), BusinessKind::Distributor, BusinessState::Active, 2,
            CanonicalIdentifier::fromString($parentId),
        );
        $plan = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$distributor],
            BusinessState::Deactivated,
            CanonicalIdentifier::generate(),
            'test:authorized-lifecycle-actor',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );

        try {
            DB::transaction(fn () => (new BusinessLifecycleCascadeWriter(new BusinessMappingWriter))->apply($plan));
            self::fail('An incomplete child snapshot was persisted.');
        } catch (InvalidArgumentException) {
            self::assertSame('Active', DB::table('business_entities')->where('id', $parentId)->value('state'));
            self::assertSame('Active', DB::table('business_entities')->where('id', $distributorId)->value('state'));
            self::assertSame('Active', DB::table('business_entities')->where('id', $shopId)->value('state'));
            self::assertSame(0, DB::table('business_lifecycle_cascade_snapshots')
                ->where('operation_id', $plan->snapshot->operationId->value)->count());
        }
    }

    public function test_unit_closure_deactivates_active_mapping_atomically_without_closing_parent_or_counterparty(): void
    {
        [$distributorId, $shopId] = $this->activePair();
        $mappingId = $this->insertMapping($distributorId, $shopId, $distributorId, $shopId);
        $mappingOperationId = $this->id();
        DB::table('business_mappings')->where('id', $mappingId)->update([
            'state' => 'Active',
            'version' => 2,
            'lifecycle_operation_id' => $mappingOperationId,
            'lifecycle_actor' => 'test:authorized-recipient',
            'lifecycle_reason' => 'Recipient accepted',
            'lifecycle_effective_at' => now(),
            'updated_at' => now(),
        ]);
        $entityRow = DB::table('business_entities')->where('id', $distributorId)->first();
        $mappingRow = DB::table('business_mappings')->where('id', $mappingId)->first();
        self::assertNotNull($entityRow);
        self::assertNotNull($mappingRow);
        self::assertIsString($entityRow->parent_organization_id);
        self::assertIsString($entityRow->lifecycle_operation_id);
        self::assertIsString($mappingRow->expires_at);
        $unit = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($distributorId), BusinessKind::Distributor, BusinessState::Active, 2,
            CanonicalIdentifier::fromString($entityRow->parent_organization_id),
            CanonicalIdentifier::fromString($entityRow->lifecycle_operation_id),
        );
        $mapping = new BusinessMappingRecord(
            CanonicalIdentifier::fromString($mappingId),
            BusinessMappingPair::from(CanonicalIdentifier::fromString($distributorId), BusinessKind::Distributor,
                CanonicalIdentifier::fromString($shopId), BusinessKind::Shop),
            CanonicalIdentifier::fromString($distributorId), CanonicalIdentifier::fromString($shopId),
            BusinessMappingState::Active, new DateTimeImmutable($mappingRow->expires_at), 2,
            CanonicalIdentifier::fromString($mappingOperationId),
        );
        $closureOperation = CanonicalIdentifier::generate();
        $closureAt = new DateTimeImmutable('2026-12-31T12:00:00Z');
        $plan = BusinessLifecycleCascade::closeUnit(
            $unit, [$mapping], $closureOperation, 'test:authorized-lifecycle-actor',
            'Authorized Distributor closure', 'test:approved-closure', $closureAt,
            $this->closureReadinessEvidence(
                $distributorId, $closureOperation->value, $unit->version, $closureAt, 'test:approved-closure',
            ),
        );

        try {
            DB::transaction(function () use ($plan): void {
                (new BusinessLifecycleClosureWriter(new BusinessMappingWriter))->apply($plan);
                throw new RuntimeException('Simulated failure after Business closure.');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated failure after Business closure.', $exception->getMessage());
        }
        self::assertSame('Active', DB::table('business_entities')->where('id', $distributorId)->value('state'));
        self::assertSame('Active', DB::table('business_mappings')->where('id', $mappingId)->value('state'));
        self::assertSame(0, DB::table('business_lifecycle_history')->where('operation_id', $plan->transition->operationId->value)->count());

        DB::transaction(fn () => (new BusinessLifecycleClosureWriter(new BusinessMappingWriter))->apply($plan));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertSame('Closed', DB::table('business_entities')->where('id', $distributorId)->value('state'));
        try {
            (new AuthorityScope)->resolve(CanonicalIdentifier::fromString($distributorId));
            self::fail('Closed unit remained an available authorization context.');
        } catch (InvalidArgumentException) {
            self::assertSame('Closed', DB::table('business_entities')->where('id', $distributorId)->value('state'));
        }
        self::assertSame('Active', DB::table('business_entities')->where('id', $shopId)->value('state'));
        self::assertSame('Active', DB::table('business_entities')->where('id', $entityRow->parent_organization_id)->value('state'));
        self::assertSame('Deactivated', DB::table('business_mappings')->where('id', $mappingId)->value('state'));
        self::assertNull(DB::table('business_mappings')->where('id', $mappingId)->value('parent_causation_operation_id'));
        self::assertSame('Closed', DB::table('business_lifecycle_history')
            ->where('operation_id', $plan->transition->operationId->value)->value('next_state'));
        self::assertNull(DB::table('business_mapping_history')->where('mapping_id', $mappingId)
            ->orderByDesc('version')->value('parent_causation_operation_id'));

        try {
            DB::transaction(fn () => (new BusinessLifecycleClosureWriter(new BusinessMappingWriter))->apply($plan));
            self::fail('A stale Business closure was accepted twice.');
        } catch (InvalidArgumentException) {
            self::assertSame('Closed', DB::table('business_entities')->where('id', $distributorId)->value('state'));
            self::assertSame(1, DB::table('business_lifecycle_history')
                ->where('operation_id', $plan->transition->operationId->value)->count());
        }
    }

    public function test_unit_closure_preserves_pending_mapping_and_its_original_expiry(): void
    {
        [$distributorId, $shopId] = $this->activePair();
        $expiresAt = new DateTimeImmutable('2027-01-07T12:00:00Z');
        $mappingId = $this->insertMapping($distributorId, $shopId, $distributorId, $shopId, $expiresAt);
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        $entityRow = DB::table('business_entities')->where('id', $distributorId)->first();
        $mappingRow = DB::table('business_mappings')->where('id', $mappingId)->first();
        self::assertNotNull($entityRow);
        self::assertNotNull($mappingRow);
        self::assertIsString($entityRow->parent_organization_id);
        self::assertIsString($entityRow->lifecycle_operation_id);
        self::assertIsString($mappingRow->lifecycle_operation_id);
        self::assertIsString($mappingRow->expires_at);

        $unit = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($distributorId),
            BusinessKind::Distributor,
            BusinessState::Active,
            2,
            CanonicalIdentifier::fromString($entityRow->parent_organization_id),
            CanonicalIdentifier::fromString($entityRow->lifecycle_operation_id),
        );
        $pendingMapping = new BusinessMappingRecord(
            CanonicalIdentifier::fromString($mappingId),
            BusinessMappingPair::from(
                CanonicalIdentifier::fromString($distributorId),
                BusinessKind::Distributor,
                CanonicalIdentifier::fromString($shopId),
                BusinessKind::Shop,
            ),
            CanonicalIdentifier::fromString($distributorId),
            CanonicalIdentifier::fromString($shopId),
            BusinessMappingState::Pending,
            new DateTimeImmutable($mappingRow->expires_at),
            1,
            CanonicalIdentifier::fromString($mappingRow->lifecycle_operation_id),
        );
        $operationId = CanonicalIdentifier::generate();
        $effectiveAt = new DateTimeImmutable('2026-12-31T12:00:00Z');
        $plan = BusinessLifecycleCascade::closeUnit(
            $unit,
            [$pendingMapping],
            $operationId,
            'test:authorized-lifecycle-actor',
            'Authorized Distributor closure',
            'test:approved-closure',
            $effectiveAt,
            $this->closureReadinessEvidence(
                $distributorId,
                $operationId->value,
                $unit->version,
                $effectiveAt,
                'test:approved-closure',
            ),
        );

        self::assertSame([], $plan->mappingTransitions);
        DB::transaction(fn () => (new BusinessLifecycleClosureWriter(new BusinessMappingWriter))->apply($plan));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertSame('Closed', DB::table('business_entities')->where('id', $distributorId)->value('state'));
        self::assertSame('Active', DB::table('business_entities')->where('id', $shopId)->value('state'));
        self::assertSame('Pending', DB::table('business_mappings')->where('id', $mappingId)->value('state'));
        self::assertSame(1, DB::table('business_mappings')->where('id', $mappingId)->value('version'));
        self::assertSame($mappingRow->expires_at, DB::table('business_mappings')->where('id', $mappingId)->value('expires_at'));
        self::assertSame(1, DB::table('business_mapping_history')->where('mapping_id', $mappingId)->count());
        self::assertSame('Pending', DB::table('business_mapping_history')->where('mapping_id', $mappingId)
            ->value('next_state'));
    }

    public function test_organization_closure_persists_only_after_every_exact_direct_child_is_closed(): void
    {
        $parentId = $this->organization();
        $this->activateOrganization($parentId);
        $distributorId = $this->unit('distributor', $parentId);
        $shopId = $this->unit('shop', $parentId);
        $childOperations = [];
        foreach ([$distributorId, $shopId] as $childId) {
            $operation = $this->id();
            $childOperations[$childId] = $operation;
            DB::table('business_entities')->where('id', $childId)->update([
                'state' => 'Closed',
                'version' => 2,
                'lifecycle_operation_id' => $operation,
                'lifecycle_actor' => 'test:authorized-lifecycle-actor',
                'lifecycle_reason' => 'Individually authorized unit closure',
                'lifecycle_effective_at' => now(),
                'parent_causation_operation_id' => null,
                'updated_at' => now(),
            ]);
        }
        $parent = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($parentId), BusinessKind::Organization, BusinessState::Active, 2,
        );
        $children = [
            new BusinessLifecycleEntityVersion(CanonicalIdentifier::fromString($distributorId), BusinessKind::Distributor,
                BusinessState::Closed, 2, CanonicalIdentifier::fromString($parentId),
                CanonicalIdentifier::fromString($childOperations[$distributorId])),
            new BusinessLifecycleEntityVersion(CanonicalIdentifier::fromString($shopId), BusinessKind::Shop,
                BusinessState::Closed, 2, CanonicalIdentifier::fromString($parentId),
                CanonicalIdentifier::fromString($childOperations[$shopId])),
        ];
        $closureOperation = CanonicalIdentifier::generate();
        $closureAt = new DateTimeImmutable('2026-12-31T13:00:00Z');
        $plan = BusinessLifecycleCascade::closeOrganization(
            $parent,
            $children,
            $closureOperation,
            'test:authorized-lifecycle-actor',
            'Authorized Organization closure',
            'test:approved-closure',
            $closureAt,
            $this->closureReadinessEvidence(
                $parentId, $closureOperation->value, $parent->version, $closureAt, 'test:approved-closure',
            ),
        );

        $incomplete = new BusinessLifecycleOrganizationClosurePlan(
            $plan->transition,
            [
                $children[0],
                new BusinessLifecycleEntityVersion(CanonicalIdentifier::fromString($shopId), BusinessKind::Shop,
                    BusinessState::Active, 2, CanonicalIdentifier::fromString($parentId),
                    CanonicalIdentifier::fromString($childOperations[$shopId])),
            ],
            $plan->readinessEvidence,
            $plan->actorReference,
            $plan->reason,
            $plan->approvalReference,
            $plan->effectiveAt,
        );
        try {
            DB::transaction(fn () => (new BusinessLifecycleOrganizationClosureWriter)->apply($incomplete));
            self::fail('An Organization closure plan with an open child was accepted.');
        } catch (InvalidArgumentException) {
            self::assertSame('Active', DB::table('business_entities')->where('id', $parentId)->value('state'));
            self::assertSame(0, DB::table('business_lifecycle_history')->where('operation_id', $plan->transition->operationId->value)->count());
        }

        $staleChildProvenance = new BusinessLifecycleOrganizationClosurePlan(
            $plan->transition,
            [
                $children[0],
                new BusinessLifecycleEntityVersion(
                    CanonicalIdentifier::fromString($shopId),
                    BusinessKind::Shop,
                    BusinessState::Closed,
                    2,
                    CanonicalIdentifier::fromString($parentId),
                    CanonicalIdentifier::generate(),
                ),
            ],
            $plan->readinessEvidence,
            $plan->actorReference,
            $plan->reason,
            $plan->approvalReference,
            $plan->effectiveAt,
        );
        try {
            DB::transaction(fn () => (new BusinessLifecycleOrganizationClosureWriter)->apply($staleChildProvenance));
            self::fail('An Organization closure with mismatched child lifecycle provenance was accepted.');
        } catch (InvalidArgumentException) {
            self::assertSame('Active', DB::table('business_entities')->where('id', $parentId)->value('state'));
            self::assertSame(0, DB::table('business_lifecycle_history')->where('operation_id', $plan->transition->operationId->value)->count());
        }

        try {
            DB::transaction(function () use ($plan): void {
                (new BusinessLifecycleOrganizationClosureWriter)->apply($plan);
                throw new RuntimeException('Simulated failure after Organization closure.');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated failure after Organization closure.', $exception->getMessage());
        }
        self::assertSame('Active', DB::table('business_entities')->where('id', $parentId)->value('state'));
        self::assertSame(0, DB::table('business_lifecycle_history')->where('operation_id', $plan->transition->operationId->value)->count());

        DB::transaction(fn () => (new BusinessLifecycleOrganizationClosureWriter)->apply($plan));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertSame('Closed', DB::table('business_entities')->where('id', $parentId)->value('state'));
        try {
            (new AuthorityScope)->resolve(CanonicalIdentifier::fromString($parentId));
            self::fail('Closed Organization remained an available authorization context.');
        } catch (InvalidArgumentException) {
            self::assertSame('Closed', DB::table('business_entities')->where('id', $parentId)->value('state'));
        }
        self::assertSame(['Closed', 'Closed'], DB::table('business_entities')->whereIn('id', [$distributorId, $shopId])
            ->orderBy('id')->pluck('state')->all());
        self::assertSame($plan->transition->operationId->value, DB::table('business_lifecycle_history')
            ->where('business_id', $parentId)->orderByDesc('version')->value('operation_id'));
        self::assertSame($childOperations[$distributorId], DB::table('business_entities')->where('id', $distributorId)
            ->value('lifecycle_operation_id'));
        self::assertSame($childOperations[$shopId], DB::table('business_entities')->where('id', $shopId)
            ->value('lifecycle_operation_id'));
        try {
            DB::transaction(fn () => (new BusinessLifecycleOrganizationClosureWriter)->apply($plan));
            self::fail('A stale Organization closure was accepted twice.');
        } catch (InvalidArgumentException) {
            self::assertSame('Closed', DB::table('business_entities')->where('id', $parentId)->value('state'));
            self::assertSame(1, DB::table('business_lifecycle_history')
                ->where('operation_id', $plan->transition->operationId->value)->count());
        }
    }

    public function test_provider_suspension_changes_only_the_provider_and_keeps_customer_organizations_independent(): void
    {
        $providerId = $this->provider();
        $organizationId = $this->organization($providerId);
        $this->activateOrganization($organizationId);
        $unitId = $this->unit('distributor', $organizationId);
        $providerRow = DB::table('business_entities')->where('id', $providerId)->first();
        self::assertNotNull($providerRow);
        self::assertIsString($providerRow->lifecycle_operation_id);
        $provider = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($providerId),
            BusinessKind::Provider,
            BusinessState::Active,
            2,
            null,
            CanonicalIdentifier::fromString($providerRow->lifecycle_operation_id),
        );
        $plan = BusinessLifecycleProviderPolicy::transition(
            $provider,
            BusinessState::Suspended,
            CanonicalIdentifier::generate(),
            'test:authorized-lifecycle-actor',
            'Authorized independent Provider suspension',
            'test:approved-provider-suspension',
            new DateTimeImmutable('2026-12-31T14:00:00Z'),
        );

        DB::transaction(fn () => (new BusinessLifecycleProviderWriter)->apply($plan));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertSame('Suspended', DB::table('business_entities')->where('id', $providerId)->value('state'));
        self::assertSame('Active', DB::table('business_entities')->where('id', $organizationId)->value('state'));
        self::assertSame('Active', DB::table('business_entities')->where('id', $unitId)->value('state'));
        self::assertSame('sub', DB::table('service_provider_relationships')->where('organization_id', $organizationId)
            ->value('provider_kind'));
        self::assertSame($providerId, DB::table('service_provider_relationships')->where('organization_id', $organizationId)
            ->value('sub_portal_id'));
    }

    public function test_provider_closure_preserves_customer_organization_and_provider_relationship(): void
    {
        $providerId = $this->provider();
        $organizationId = $this->organization($providerId);
        $this->activateOrganization($organizationId);
        $providerRow = DB::table('business_entities')->where('id', $providerId)->first();
        self::assertNotNull($providerRow);
        self::assertIsString($providerRow->lifecycle_operation_id);
        $provider = new BusinessLifecycleEntityVersion(
            CanonicalIdentifier::fromString($providerId),
            BusinessKind::Provider,
            BusinessState::Active,
            2,
            null,
            CanonicalIdentifier::fromString($providerRow->lifecycle_operation_id),
        );
        $plan = BusinessLifecycleProviderPolicy::transition(
            $provider,
            BusinessState::Closed,
            CanonicalIdentifier::generate(),
            'test:authorized-lifecycle-actor',
            'Authorized independent Provider closure',
            'test:approved-provider-closure',
            new DateTimeImmutable('2026-12-31T14:00:00Z'),
        );

        try {
            DB::transaction(function () use ($plan): void {
                (new BusinessLifecycleProviderWriter)->apply($plan);
                throw new RuntimeException('Simulated failure after Provider closure.');
            });
        } catch (RuntimeException $exception) {
            self::assertSame('Simulated failure after Provider closure.', $exception->getMessage());
        }
        self::assertSame('Active', DB::table('business_entities')->where('id', $providerId)->value('state'));
        self::assertSame(0, DB::table('business_lifecycle_history')
            ->where('operation_id', $plan->transition->operationId->value)->count());

        DB::transaction(fn () => (new BusinessLifecycleProviderWriter)->apply($plan));
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');

        self::assertSame('Closed', DB::table('business_entities')->where('id', $providerId)->value('state'));
        try {
            (new AuthorityScope)->resolve(CanonicalIdentifier::fromString($providerId));
            self::fail('Closed Provider remained an available authorization context.');
        } catch (InvalidArgumentException) {
            self::assertSame('Closed', DB::table('business_entities')->where('id', $providerId)->value('state'));
        }
        self::assertSame('Active', DB::table('business_entities')->where('id', $organizationId)->value('state'));
        self::assertSame('sub', DB::table('service_provider_relationships')->where('organization_id', $organizationId)
            ->value('provider_kind'));
        self::assertSame($providerId, DB::table('service_provider_relationships')->where('organization_id', $organizationId)
            ->value('sub_portal_id'));
        self::assertSame(1, DB::table('business_lifecycle_history')
            ->where('operation_id', $plan->transition->operationId->value)->count());
        try {
            DB::transaction(fn () => (new BusinessLifecycleProviderWriter)->apply($plan));
            self::fail('Stale Provider closure plan was accepted twice.');
        } catch (InvalidArgumentException) {
            self::assertSame('Closed', DB::table('business_entities')->where('id', $providerId)->value('state'));
            self::assertSame(1, DB::table('business_lifecycle_history')
                ->where('operation_id', $plan->transition->operationId->value)->count());
        }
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
        $tables = [
            'business_mappings',
            'business_mapping_history',
            'business_lifecycle_cascade_snapshots',
            'business_lifecycle_cascade_children',
            'business_lifecycle_cascade_mappings',
        ];
        self::assertSame(5, DB::table('pg_class')->whereIn('relname', $tables)->where('relrowsecurity', true)->count());
        self::assertSame(0, DB::table('pg_policies')->whereIn('tablename', $tables)->count());
    }
}
