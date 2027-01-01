<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\BusinessIdentity\BusinessClosureReadinessEvidence;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessLifecycleCascade;
use App\Domain\BusinessIdentity\BusinessLifecycleEntityVersion;
use App\Domain\BusinessIdentity\BusinessState;
use App\Domain\BusinessRelationships\BusinessMappingEndpoint;
use App\Domain\BusinessRelationships\BusinessMappingPair;
use App\Domain\BusinessRelationships\BusinessMappingRecord;
use App\Domain\BusinessRelationships\BusinessMappingState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

final class BusinessLifecycleCascadeTest extends TestCase
{
    private function id(): CanonicalIdentifier
    {
        return CanonicalIdentifier::generate();
    }

    private function parent(BusinessState $state = BusinessState::Active, int $version = 4, ?CanonicalIdentifier $operation = null): BusinessLifecycleEntityVersion
    {
        return new BusinessLifecycleEntityVersion($this->id(), BusinessKind::Organization, $state, $version, null, $operation);
    }

    private function child(
        CanonicalIdentifier $parent,
        BusinessState $state,
        int $version = 1,
        ?CanonicalIdentifier $operation = null,
        ?BusinessKind $kind = null,
    ): BusinessLifecycleEntityVersion {
        return new BusinessLifecycleEntityVersion($this->id(), $kind ?? BusinessKind::Shop, $state, $version, $parent, $operation);
    }

    #[Test]
    public function parent_suspension_changes_only_active_direct_children_and_snapshots_every_child(): void
    {
        $parent = $this->parent();
        $active = $this->child($parent->id, BusinessState::Active, 3);
        $suspended = $this->child($parent->id, BusinessState::Suspended, 7, null, BusinessKind::Distributor);
        $deactivated = $this->child($parent->id, BusinessState::Deactivated);
        $closed = $this->child($parent->id, BusinessState::Closed);
        $operation = $this->id();

        $plan = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$active, $suspended, $deactivated, $closed],
            BusinessState::Suspended,
            $operation,
            'actor:authorized-user',
            'Authorized parent suspension',
            'approval:configured-policy',
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );

        self::assertCount(2, $plan->transitions);
        self::assertSame(BusinessState::Active, $plan->transitions[0]->from);
        self::assertSame(BusinessState::Suspended, $plan->transitions[0]->to);
        self::assertSame($parent->id->value, $plan->snapshot->parentOrganizationId->value);
        self::assertCount(4, $plan->snapshot->children);
        self::assertTrue($plan->snapshot->children[0]->changedByOperation);
        self::assertFalse($plan->snapshot->children[1]->changedByOperation);
        self::assertFalse($plan->snapshot->children[2]->changedByOperation);
        self::assertFalse($plan->snapshot->children[3]->changedByOperation);
        self::assertSame(3, $plan->snapshot->children[0]->priorVersion);
        self::assertSame(4, $plan->snapshot->children[0]->appliedVersion);
        self::assertNotNull($plan->snapshot->children[0]->appliedOperationId);
        self::assertNotSame($operation->value, $plan->snapshot->children[0]->appliedOperationId->value);
        self::assertSame($operation->value, $plan->transitions[1]->parentCausationOperationId?->value);
    }

    #[Test]
    public function unit_closure_deactivates_only_active_mappings_and_leaves_pending_requests_independent(): void
    {
        $parent = $this->parent();
        $distributor = $this->child($parent->id, BusinessState::Active, 4, null, BusinessKind::Distributor);
        $shop = $this->child($parent->id, BusinessState::Active, 5, null, BusinessKind::Shop);
        $pair = BusinessMappingPair::from($distributor->id, BusinessKind::Distributor, $shop->id, BusinessKind::Shop);
        $expiry = new DateTimeImmutable('2027-01-07T12:00:00Z');
        $active = new BusinessMappingRecord($this->id(), $pair, $distributor->id, $shop->id,
            BusinessMappingState::Active, $expiry, 7);
        $pending = new BusinessMappingRecord($this->id(), $pair, $shop->id, $distributor->id,
            BusinessMappingState::Pending, $expiry, 3);
        $at = new DateTimeImmutable('2026-12-31T12:00:00Z');
        $operation = $this->id();

        $plan = BusinessLifecycleCascade::closeUnit(
            $distributor,
            [$active, $pending],
            $operation,
            'actor:authorized-user',
            'Authorized unit closure',
            'approval:configured-policy',
            $at,
            $this->closureReadiness($distributor, $operation, $at, 'approval:configured-policy'),
        );

        self::assertSame(BusinessState::Closed, $plan->transition->to);
        self::assertSame($parent->id->value, $plan->parentOrganizationId->value);
        self::assertSame($distributor->version, $plan->transition->expectedVersion);
        self::assertCount(1, $plan->mappingTransitions);
        self::assertSame($active->id->value, $plan->mappingTransitions[0]->mappingId->value);
        self::assertSame(BusinessMappingState::Deactivated, $plan->mappingTransitions[0]->to);
        self::assertNull($plan->mappingTransitions[0]->parentCausationOperationId);
        self::assertSame($at, $plan->mappingTransitions[0]->effectiveAt);
    }

    #[Test]
    public function unit_closure_rejects_a_version_that_cannot_be_advanced(): void
    {
        $parent = $this->parent();
        $unit = $this->child($parent->id, BusinessState::Active, PHP_INT_MAX);
        $operation = $this->id();
        $at = new DateTimeImmutable('2026-12-31T12:00:00Z');

        try {
            BusinessLifecycleCascade::closeUnit(
                $unit,
                [],
                $operation,
                'actor:authorized-user',
                'Authorized unit closure',
                'approval:configured-policy',
                $at,
                $this->closureReadiness($unit, $operation, $at, 'approval:configured-policy'),
            );
            self::fail('A lifecycle transition with an unrepresentable next version was planned.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Business lifecycle transition version cannot advance.', $exception->getMessage());
        }
    }

    #[Test]
    public function closure_rejects_unresolved_or_mismatched_readiness_evidence(): void
    {
        $parent = $this->parent();
        $unit = $this->child($parent->id, BusinessState::Active);
        $operation = $this->id();
        $at = new DateTimeImmutable('2026-12-31T12:00:00Z');
        $evidence = new BusinessClosureReadinessEvidence(
            $unit->id,
            $this->id(),
            $unit->version,
            $at,
            true, true, true, false, true, true, true, true, true,
            'evidence:business-closure-readiness',
            null,
        );

        try {
            BusinessLifecycleCascade::closeUnit(
                $unit, [], $operation, 'actor:authorized-user', 'Authorized unit closure', null, $at, $evidence,
            );
            self::fail('Unresolved readiness evidence was accepted for closure.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Business closure readiness evidence is incomplete or mismatched.', $exception->getMessage());
        }

        $evidence = $this->closureReadiness($unit, $operation, $at, 'approval:reviewed-request');
        try {
            BusinessLifecycleCascade::closeUnit(
                $unit, [], $operation, 'actor:authorized-user', 'Authorized unit closure',
                'approval:different-request', $at, $evidence,
            );
            self::fail('Closure evidence for a different approval reference was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Business closure readiness evidence is incomplete or mismatched.', $exception->getMessage());
        }

    }

    #[Test]
    public function unit_closure_rejects_parent_scope_and_unrelated_mapping_rows(): void
    {
        $parent = $this->parent();
        $child = $this->child($parent->id, BusinessState::Active);
        $otherChild = $this->child($parent->id, BusinessState::Active, 1, null, BusinessKind::Distributor);
        $otherShopId = $this->id();
        $unrelated = new BusinessMappingRecord(
            $this->id(),
            BusinessMappingPair::from($otherChild->id, BusinessKind::Distributor, $otherShopId, BusinessKind::Shop),
            $otherChild->id,
            $otherShopId,
            BusinessMappingState::Pending,
            new DateTimeImmutable('2027-01-07T12:00:00Z'),
            1,
        );

        try {
            $operation = $this->id();
            $at = new DateTimeImmutable('2026-12-31T12:00:00Z');
            BusinessLifecycleCascade::closeUnit(
                $parent, [], $operation, 'actor:authorized-user', 'Close', null, $at,
                $this->closureReadiness($parent, $operation, $at),
            );
            self::fail('An Organization used the independent unit-closure operation.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }
        try {
            $operation = $this->id();
            $at = new DateTimeImmutable('2026-12-31T12:00:00Z');
            BusinessLifecycleCascade::closeUnit(
                $child, [$unrelated], $operation, 'actor:authorized-user', 'Close', null, $at,
                $this->closureReadiness($child, $operation, $at),
            );
            self::fail('An unrelated Mapping entered a closure plan.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }
    }

    #[Test]
    public function organization_closure_requires_the_exact_set_of_individually_closed_direct_children(): void
    {
        $parent = $this->parent(BusinessState::Active, 8);
        $closedDistributor = $this->child($parent->id, BusinessState::Closed, 6, null, BusinessKind::Distributor);
        $closedShop = $this->child($parent->id, BusinessState::Closed, 4);
        $operation = $this->id();
        $at = new DateTimeImmutable('2026-12-31T12:00:00Z');
        $plan = BusinessLifecycleCascade::closeOrganization(
            $parent,
            [$closedDistributor, $closedShop],
            $operation,
            'actor:authorized-user',
            'Organization closure after independent child closure',
            'approval:configured-policy',
            $at,
            $this->closureReadiness($parent, $operation, $at, 'approval:configured-policy'),
        );

        self::assertSame(BusinessKind::Organization, $plan->transition->kind);
        self::assertSame(BusinessState::Active, $plan->transition->from);
        self::assertSame(BusinessState::Closed, $plan->transition->to);
        self::assertSame(8, $plan->transition->expectedVersion);
        self::assertCount(2, $plan->children);
        self::assertSame($closedDistributor->id->value, $plan->children[0]->id->value);

        foreach ([[$closedDistributor, $closedDistributor], [$closedDistributor, $this->child($parent->id, BusinessState::Active)]] as $children) {
            try {
                BusinessLifecycleCascade::closeOrganization(
                    $parent,
                    $children,
                    $this->id(),
                    'actor:authorized-user',
                    'Invalid Organization closure',
                    null,
                    $at,
                    $this->closureReadiness($parent, $this->id(), $at),
                );
                self::fail('Duplicate or open direct children passed Organization closure preconditions.');
            } catch (Throwable $exception) {
                self::assertInstanceOf(InvalidArgumentException::class, $exception);
            }
        }
    }

    #[Test]
    public function parent_deactivation_captures_active_and_suspended_prior_states_exactly(): void
    {
        $parent = $this->parent();
        $active = $this->child($parent->id, BusinessState::Active, 2);
        $suspended = $this->child($parent->id, BusinessState::Suspended, 9);
        $alreadyDeactivated = $this->child($parent->id, BusinessState::Deactivated, 5);
        $operation = $this->id();

        $plan = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$active, $suspended, $alreadyDeactivated],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );

        self::assertCount(3, $plan->transitions);
        self::assertSame(BusinessState::Deactivated, $plan->transitions[1]->to);
        self::assertSame(BusinessState::Active, $plan->snapshot->children[0]->priorState);
        self::assertSame(BusinessState::Suspended, $plan->snapshot->children[1]->priorState);
        self::assertFalse($plan->snapshot->children[2]->changedByOperation);
    }

    #[Test]
    public function parent_cascade_deactivates_only_active_mappings_of_changed_children_and_preserves_expiry(): void
    {
        $parent = $this->parent();
        $distributor = $this->child($parent->id, BusinessState::Active, 3, null, BusinessKind::Distributor);
        $shop = $this->child($parent->id, BusinessState::Suspended, 8, null, BusinessKind::Shop);
        $untouched = $this->child($parent->id, BusinessState::Deactivated, 2, null, BusinessKind::Shop);
        $expiry = new DateTimeImmutable('2027-01-07T11:00:00Z');
        $mapping = new BusinessMappingRecord(
            $this->id(),
            BusinessMappingPair::from($distributor->id, BusinessKind::Distributor, $shop->id, BusinessKind::Shop),
            $distributor->id,
            $shop->id,
            BusinessMappingState::Active,
            $expiry,
            5,
        );
        $pending = new BusinessMappingRecord(
            $this->id(),
            BusinessMappingPair::from($distributor->id, BusinessKind::Distributor, $untouched->id, BusinessKind::Shop),
            $distributor->id,
            $untouched->id,
            BusinessMappingState::Pending,
            $expiry,
            2,
        );
        $operation = $this->id();

        $plan = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$distributor, $shop, $untouched],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
            [$mapping, $pending],
        );

        self::assertCount(1, $plan->mappingTransitions);
        self::assertSame(BusinessMappingState::Deactivated, $plan->mappingTransitions[0]->to);
        self::assertSame($operation->value, $plan->mappingTransitions[0]->parentCausationOperationId?->value);
        self::assertCount(2, $plan->snapshot->mappings);
        self::assertTrue($plan->snapshot->mappings[0]->changedByOperation);
        self::assertSame($expiry, $plan->snapshot->mappings[0]->expiresAt);
        self::assertFalse($plan->snapshot->mappings[1]->changedByOperation);
    }

    #[Test]
    public function restoration_reactivates_a_mapping_only_when_snapshot_and_both_endpoints_still_match(): void
    {
        $parent = $this->parent();
        $distributor = $this->child($parent->id, BusinessState::Active, 3, null, BusinessKind::Distributor);
        $shop = $this->child($parent->id, BusinessState::Active, 4, null, BusinessKind::Shop);
        $expiry = new DateTimeImmutable('2027-01-07T11:00:00Z');
        $mapping = new BusinessMappingRecord(
            $this->id(),
            BusinessMappingPair::from($distributor->id, BusinessKind::Distributor, $shop->id, BusinessKind::Shop),
            $distributor->id,
            $shop->id,
            BusinessMappingState::Active,
            $expiry,
            5,
        );
        $operation = $this->id();
        $cascade = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$distributor, $shop],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
            [$mapping],
        );
        $mappingPlan = $cascade->mappingTransitions[0];
        $currentMapping = new BusinessMappingRecord(
            $mapping->id,
            $mapping->pair,
            $mapping->initiatorId,
            $mapping->recipientId,
            BusinessMappingState::Deactivated,
            $expiry,
            6,
            $mappingPlan->operationId,
            $operation,
        );
        $restoreOperation = $this->id();
        $restoration = BusinessLifecycleCascade::restoreChildren(
            new BusinessLifecycleEntityVersion($parent->id, BusinessKind::Organization, BusinessState::Deactivated,
                $parent->version + 1, null, $operation),
            [
                new BusinessLifecycleEntityVersion($distributor->id, BusinessKind::Distributor, BusinessState::Deactivated, 4, $parent->id,
                    $cascade->snapshot->children[0]->appliedOperationId, $operation),
                new BusinessLifecycleEntityVersion($shop->id, BusinessKind::Shop, BusinessState::Deactivated, 5, $parent->id,
                    $cascade->snapshot->children[1]->appliedOperationId, $operation),
            ],
            $cascade->snapshot,
            $restoreOperation,
            [$currentMapping],
            [
                new BusinessMappingEndpoint($distributor->id, BusinessKind::Distributor, BusinessState::Deactivated, true, 5),
                new BusinessMappingEndpoint($shop->id, BusinessKind::Shop, BusinessState::Deactivated, true, 6),
            ],
            'actor:authorized-user',
            'Authorized exact restoration',
            new DateTimeImmutable('2026-12-31T13:00:00Z'),
        );

        self::assertSame(BusinessState::Active, $restoration->parentTransition->to);
        self::assertSame($restoreOperation->value, $restoration->parentTransition->operationId->value);
        self::assertSame($operation->value, $restoration->parentTransition->parentCausationOperationId?->value);
        self::assertCount(1, $restoration->mappingTransitions);
        self::assertSame(BusinessMappingState::Active, $restoration->mappingTransitions[0]->to);
        self::assertSame($operation->value, $restoration->mappingTransitions[0]->parentCausationOperationId?->value);

        $inactiveEndpoint = new BusinessMappingEndpoint($shop->id, BusinessKind::Shop, BusinessState::Deactivated, false, 6);
        $preserved = BusinessLifecycleCascade::restoreChildren(
            new BusinessLifecycleEntityVersion($parent->id, BusinessKind::Organization, BusinessState::Deactivated,
                $parent->version + 1, null, $operation),
            [
                new BusinessLifecycleEntityVersion($distributor->id, BusinessKind::Distributor, BusinessState::Deactivated, 4, $parent->id,
                    $cascade->snapshot->children[0]->appliedOperationId, $operation),
                new BusinessLifecycleEntityVersion($shop->id, BusinessKind::Shop, BusinessState::Deactivated, 5, $parent->id,
                    $cascade->snapshot->children[1]->appliedOperationId, $operation),
            ],
            $cascade->snapshot,
            $restoreOperation,
            [$currentMapping],
            [
                new BusinessMappingEndpoint($distributor->id, BusinessKind::Distributor, BusinessState::Deactivated, true, 5),
                $inactiveEndpoint,
            ],
            'actor:authorized-user',
            'Authorized exact restoration',
            new DateTimeImmutable('2026-12-31T13:00:00Z'),
        );
        self::assertCount(0, $preserved->mappingTransitions);
        self::assertCount(1, $preserved->preservedMappings);
    }

    #[Test]
    public function restoration_returns_only_exact_causation_and_version_matches_to_their_recorded_states(): void
    {
        $parent = $this->parent();
        $active = $this->child($parent->id, BusinessState::Active, 2);
        $suspended = $this->child($parent->id, BusinessState::Suspended, 5);
        $operation = $this->id();
        $cascade = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$active, $suspended],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );
        $restoreOperation = $this->id();
        $restoredParent = new BusinessLifecycleEntityVersion($parent->id, BusinessKind::Organization,
            BusinessState::Deactivated, $parent->version + 1, null, $operation);
        $currentActive = new BusinessLifecycleEntityVersion(
            $active->id,
            $active->kind,
            BusinessState::Deactivated,
            $active->version + 1,
            $parent->id,
            $cascade->snapshot->children[0]->appliedOperationId,
            $operation,
        );
        $independentlyRestricted = new BusinessLifecycleEntityVersion(
            $suspended->id,
            $suspended->kind,
            BusinessState::Suspended,
            $suspended->version + 2,
            $parent->id,
            $this->id(),
            null,
        );

        $plan = BusinessLifecycleCascade::restoreChildren(
            $restoredParent,
            [$currentActive, $independentlyRestricted],
            $cascade->snapshot,
            $restoreOperation,
            actorReference: 'actor:authorized-user',
            reason: 'Authorized exact restoration',
            effectiveAt: new DateTimeImmutable('2026-12-31T13:00:00Z'),
        );

        self::assertSame(BusinessState::Active, $plan->parentTransition->to);
        self::assertSame($operation->value, $plan->parentTransition->parentCausationOperationId?->value);
        self::assertCount(1, $plan->transitions);
        self::assertSame(BusinessState::Active, $plan->transitions[0]->to);
        self::assertSame($active->id->value, $plan->transitions[0]->businessId->value);
        self::assertCount(1, $plan->preservedEntries);
        self::assertSame($suspended->id->value, $plan->preservedEntries[0]->businessId->value);
    }

    #[Test]
    public function a_deactivated_child_restores_to_its_preexisting_suspension_without_becoming_active(): void
    {
        $parent = $this->parent();
        $suspended = $this->child($parent->id, BusinessState::Suspended, 6);
        $operation = $this->id();
        $cascade = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$suspended],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );
        $restoreOperation = $this->id();
        $plan = BusinessLifecycleCascade::restoreChildren(
            new BusinessLifecycleEntityVersion(
                $parent->id,
                BusinessKind::Organization,
                BusinessState::Deactivated,
                $parent->version + 1,
                null,
                $operation,
            ),
            [new BusinessLifecycleEntityVersion(
                $suspended->id,
                $suspended->kind,
                BusinessState::Deactivated,
                $suspended->version + 1,
                $parent->id,
                $cascade->snapshot->children[0]->appliedOperationId,
                $operation,
            )],
            $cascade->snapshot,
            $restoreOperation,
            actorReference: 'actor:authorized-user',
            reason: 'Authorized exact restoration',
            effectiveAt: new DateTimeImmutable('2026-12-31T13:00:00Z'),
        );

        self::assertSame(BusinessState::Active, $plan->parentTransition->to);
        self::assertCount(1, $plan->transitions);
        self::assertSame(BusinessState::Suspended, $plan->transitions[0]->to);
    }

    #[Test]
    public function a_deactivated_parent_is_not_restored_as_active_when_its_snapshot_was_suspended(): void
    {
        $parent = $this->parent(BusinessState::Suspended, 5);
        $child = $this->child($parent->id, BusinessState::Suspended, 3);
        $operation = $this->id();
        $cascade = BusinessLifecycleCascade::restrictChildren(
            $parent,
            [$child],
            BusinessState::Deactivated,
            $operation,
            'actor:authorized-user',
            'Authorized parent deactivation',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        );

        try {
            BusinessLifecycleCascade::restoreChildren(
                new BusinessLifecycleEntityVersion(
                    $parent->id,
                    BusinessKind::Organization,
                    BusinessState::Deactivated,
                    $parent->version + 1,
                    null,
                    $operation,
                ),
                [new BusinessLifecycleEntityVersion(
                    $child->id,
                    $child->kind,
                    BusinessState::Deactivated,
                    $child->version + 1,
                    $parent->id,
                    $cascade->snapshot->children[0]->appliedOperationId,
                    $operation,
                )],
                $cascade->snapshot,
                $this->id(),
                actorReference: 'actor:authorized-user',
                reason: 'Attempt exact restoration',
                effectiveAt: new DateTimeImmutable('2026-12-31T13:00:00Z'),
            );
            self::fail('A suspended Parent was restored to Active through a Deactivated cascade.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Lifecycle restoration does not match the exact current Parent operation.', $exception->getMessage());
        }
    }

    #[Test]
    public function wrong_parent_duplicate_children_and_missing_evidence_are_rejected(): void
    {
        $parent = $this->parent();
        $child = $this->child($parent->id, BusinessState::Active);
        $arguments = [
            $parent,
            [$child],
            BusinessState::Suspended,
            $this->id(),
            'actor:authorized-user',
            'Authorized parent suspension',
            null,
            new DateTimeImmutable('2026-12-31T12:00:00Z'),
        ];

        try {
            BusinessLifecycleCascade::restrictChildren($parent, [$child, $child], ...array_slice($arguments, 2));
            self::fail('Duplicate child identity was accepted.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        try {
            BusinessLifecycleCascade::restrictChildren($parent, [$this->child($this->id(), BusinessState::Active)], ...array_slice($arguments, 2));
            self::fail('A child from another Organization was accepted.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }

        $arguments[4] = '  ';
        try {
            BusinessLifecycleCascade::restrictChildren(...$arguments);
            self::fail('Missing actor evidence was accepted.');
        } catch (Throwable $exception) {
            self::assertInstanceOf(InvalidArgumentException::class, $exception);
        }
    }

    private function closureReadiness(
        BusinessLifecycleEntityVersion $entity,
        CanonicalIdentifier $operation,
        DateTimeImmutable $effectiveAt,
        ?string $approvalReference = null,
    ): BusinessClosureReadinessEvidence {
        return new BusinessClosureReadinessEvidence(
            $entity->id,
            $operation,
            $entity->version,
            $effectiveAt,
            true, true, true, true, true, true, true, true, true,
            'evidence:business-closure-readiness',
            $approvalReference,
        );
    }
}
