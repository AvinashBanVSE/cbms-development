<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Domain\BusinessRelationships\BusinessMappingEndpoint;
use App\Domain\BusinessRelationships\BusinessMappingRecord;
use App\Domain\BusinessRelationships\BusinessMappingState;
use App\Domain\BusinessRelationships\BusinessMappingTransitionPlan;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Plans exact Organization cascades and causation-checked child restoration. */
final class BusinessLifecycleCascade
{
    /**
     * Plan closure of one Distributor or Shop without changing its Parent or any counterparty.
     * Pending requests retain their independent decision and expiry lifecycle.
     *
     * @param  list<mixed>  $mappings
     */
    public static function closeUnit(
        BusinessLifecycleEntityVersion $unit,
        array $mappings,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
        ?string $approvalReference,
        DateTimeImmutable $effectiveAt,
        BusinessClosureReadinessEvidence $readinessEvidence,
    ): BusinessLifecycleClosurePlan {
        if (! $unit->kind->isUnit() || ! $unit->state->permits(BusinessState::Closed)) {
            throw new InvalidArgumentException('Business unit closure is not permitted.');
        }
        $parentOrganizationId = $unit->parentOrganizationId ?? throw new InvalidArgumentException(
            'Business unit closure requires its exact structural Parent.',
        );
        self::requireOperationEvidence($actorReference, $reason, $operationId);
        if (! $readinessEvidence->passesFor(
            $unit->id, $operationId, $unit->version, $effectiveAt, $approvalReference,
        )) {
            throw new InvalidArgumentException('Business closure readiness evidence is incomplete or mismatched.');
        }

        $transition = new BusinessLifecycleTransition(
            $unit->id,
            $unit->kind,
            $unit->state,
            BusinessState::Closed,
            $unit->version,
            $operationId,
        );
        $seen = [];
        $mappingTransitions = [];
        foreach ($mappings as $mapping) {
            if (! $mapping instanceof BusinessMappingRecord || isset($seen[$mapping->id->value]) ||
                ($mapping->pair->distributorId->value !== $unit->id->value &&
                    $mapping->pair->shopId->value !== $unit->id->value)) {
                throw new InvalidArgumentException('Closure mapping set is invalid or unrelated to the exact unit.');
            }
            $seen[$mapping->id->value] = true;
            if ($mapping->state !== BusinessMappingState::Active) {
                continue;
            }
            $mappingTransitions[] = new BusinessMappingTransitionPlan(
                $mapping->id,
                BusinessMappingState::Active,
                BusinessMappingState::Deactivated,
                $mapping->version,
                CanonicalIdentifier::generate(),
                $actorReference,
                $reason,
                $effectiveAt,
            );
        }

        return new BusinessLifecycleClosurePlan(
            $transition,
            $parentOrganizationId,
            $mappingTransitions,
            $readinessEvidence,
            $actorReference,
            $reason,
            $approvalReference,
            $effectiveAt,
        );
    }

    /**
     * Build the exact Organization closure precondition. Every current direct child must already be Closed
     * by its own operation; this plan never cascades child closure or changes mappings.
     *
     * @param  list<mixed>  $children
     */
    public static function closeOrganization(
        BusinessLifecycleEntityVersion $parent,
        array $children,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
        ?string $approvalReference,
        DateTimeImmutable $effectiveAt,
        BusinessClosureReadinessEvidence $readinessEvidence,
    ): BusinessLifecycleOrganizationClosurePlan {
        if ($parent->kind !== BusinessKind::Organization || ! $parent->state->permits(BusinessState::Closed)) {
            throw new InvalidArgumentException('Organization closure is not permitted.');
        }
        self::requireOperationEvidence($actorReference, $reason, $operationId);
        if (! $readinessEvidence->passesFor(
            $parent->id, $operationId, $parent->version, $effectiveAt, $approvalReference,
        )) {
            throw new InvalidArgumentException('Business closure readiness evidence is incomplete or mismatched.');
        }

        $seen = [];
        foreach ($children as $child) {
            if (! $child instanceof BusinessLifecycleEntityVersion || ! $child->kind->isUnit() ||
                $child->parentOrganizationId?->value !== $parent->id->value || $child->state !== BusinessState::Closed ||
                isset($seen[$child->id->value])) {
                throw new InvalidArgumentException('Organization closure requires unique individually Closed direct children.');
            }
            $seen[$child->id->value] = true;
        }

        return new BusinessLifecycleOrganizationClosurePlan(
            new BusinessLifecycleTransition(
                $parent->id,
                BusinessKind::Organization,
                $parent->state,
                BusinessState::Closed,
                $parent->version,
                $operationId,
            ),
            $children,
            $readinessEvidence,
            $actorReference,
            $reason,
            $approvalReference,
            $effectiveAt,
        );
    }

    /**
     * @param  list<mixed>  $children
     * @param  list<mixed>  $mappings
     */
    public static function restrictChildren(
        BusinessLifecycleEntityVersion $parent,
        array $children,
        BusinessState $nextParentState,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
        ?string $approvalReference,
        DateTimeImmutable $effectiveAt,
        array $mappings = [],
    ): BusinessLifecycleCascadePlan {
        if ($parent->kind !== BusinessKind::Organization || ! in_array($nextParentState, [
            BusinessState::Suspended,
            BusinessState::Deactivated,
        ], true) || ! $parent->state->permits($nextParentState)) {
            throw new InvalidArgumentException('Parent lifecycle operation is not permitted.');
        }
        self::requireOperationEvidence($actorReference, $reason, $operationId);

        $seen = [$parent->id->value => true];
        $childIds = [];
        $changedChildIds = [];
        $transitions = [new BusinessLifecycleTransition(
            $parent->id,
            $parent->kind,
            $parent->state,
            $nextParentState,
            $parent->version,
            $operationId,
        )];
        $entries = [];

        foreach ($children as $child) {
            if (! $child instanceof BusinessLifecycleEntityVersion || ! $child->kind->isUnit() ||
                $child->parentOrganizationId?->value !== $parent->id->value || isset($seen[$child->id->value])) {
                throw new InvalidArgumentException('Cascade child is not a unique direct child of the exact Organization.');
            }
            $seen[$child->id->value] = true;
            $childIds[$child->id->value] = true;

            $nextChildState = self::cascadedState($child->state, $nextParentState);
            $changed = $nextChildState !== $child->state;
            $appliedOperationId = $changed ? CanonicalIdentifier::generate() : null;
            $entries[] = new BusinessLifecycleSnapshotEntry(
                $child->id,
                $child->kind,
                $parent->id,
                $child->state,
                $child->version,
                $nextChildState,
                $changed ? $child->version + 1 : null,
                $appliedOperationId,
                $changed,
            );
            if ($changed) {
                $changedChildIds[$child->id->value] = true;
                $transitions[] = new BusinessLifecycleTransition(
                    $child->id,
                    $child->kind,
                    $child->state,
                    $nextChildState,
                    $child->version,
                    $appliedOperationId,
                    $operationId,
                );
            }
        }

        $mappingSnapshots = [];
        $mappingTransitions = [];
        $seenMappings = [];
        foreach ($mappings as $mapping) {
            if (! $mapping instanceof BusinessMappingRecord || isset($seenMappings[$mapping->id->value]) ||
                (! isset($childIds[$mapping->pair->distributorId->value]) &&
                    ! isset($childIds[$mapping->pair->shopId->value]))) {
                throw new InvalidArgumentException('Cascade mapping is not a unique relationship of an exact direct child.');
            }
            $seenMappings[$mapping->id->value] = true;
            $affectsChangedChild = isset($changedChildIds[$mapping->pair->distributorId->value]) ||
                isset($changedChildIds[$mapping->pair->shopId->value]);
            $changed = $mapping->state === BusinessMappingState::Active && $affectsChangedChild;
            $nextMappingState = $changed ? BusinessMappingState::Deactivated : $mapping->state;
            $mappingOperationId = $changed ? CanonicalIdentifier::generate() : null;
            $mappingSnapshots[] = new BusinessLifecycleMappingSnapshotEntry(
                $mapping->id,
                $mapping->pair->distributorId,
                $mapping->pair->shopId,
                $mapping->state,
                $mapping->version,
                $mapping->expiresAt,
                $nextMappingState,
                $changed ? $mapping->version + 1 : null,
                $mappingOperationId,
                $changed,
            );
            if ($changed) {
                $mappingTransitions[] = new BusinessMappingTransitionPlan(
                    $mapping->id,
                    $mapping->state,
                    $nextMappingState,
                    $mapping->version,
                    $mappingOperationId,
                    $actorReference,
                    $reason,
                    $effectiveAt,
                    $operationId,
                );
            }
        }

        $snapshot = new BusinessLifecycleOperationSnapshot(
            $operationId,
            $parent->id,
            $parent->state,
            $parent->version,
            $nextParentState,
            $parent->version + 1,
            $actorReference,
            $reason,
            $approvalReference,
            $effectiveAt,
            $entries,
            $mappingSnapshots,
        );

        return new BusinessLifecycleCascadePlan($snapshot, $transitions, $mappingTransitions);
    }

    /**
     * Restore only children still at the exact state, version, and causation recorded by the snapshot.
     * Independently changed children are returned in preservedEntries and receive no transition.
     *
     * @param  list<mixed>  $currentChildren
     * @param  list<mixed>  $currentMappings
     * @param  list<mixed>  $currentEndpoints
     */
    public static function restoreChildren(
        BusinessLifecycleEntityVersion $parent,
        array $currentChildren,
        BusinessLifecycleOperationSnapshot $snapshot,
        CanonicalIdentifier $restoreOperationId,
        array $currentMappings = [],
        array $currentEndpoints = [],
        ?string $actorReference = null,
        ?string $reason = null,
        ?DateTimeImmutable $effectiveAt = null,
        ?string $approvalReference = null,
    ): BusinessLifecycleRestorationPlan {
        if ($parent->kind !== BusinessKind::Organization ||
            $parent->id->value !== $snapshot->parentOrganizationId->value ||
            $parent->state !== $snapshot->parentAppliedState ||
            $parent->lastLifecycleOperationId?->value !== $snapshot->operationId->value ||
            $parent->version !== $snapshot->parentAppliedVersion ||
            ! $parent->state->permits($snapshot->parentPriorState) ||
            $restoreOperationId->value === $snapshot->operationId->value ||
            $actorReference === null || trim($actorReference) === '' ||
            $reason === null || trim($reason) === '' || $effectiveAt === null) {
            throw new InvalidArgumentException('Lifecycle restoration does not match the exact current Parent operation.');
        }

        $parentTransition = new BusinessLifecycleTransition(
            $parent->id,
            $parent->kind,
            $parent->state,
            $snapshot->parentPriorState,
            $parent->version,
            $restoreOperationId,
            $snapshot->operationId,
        );

        $currentById = [];
        foreach ($currentChildren as $child) {
            if (! $child instanceof BusinessLifecycleEntityVersion || ! $child->kind->isUnit() ||
                $child->parentOrganizationId?->value !== $parent->id->value || isset($currentById[$child->id->value])) {
                throw new InvalidArgumentException('Restoration child is not a unique direct child of the exact Organization.');
            }
            $currentById[$child->id->value] = $child;
        }

        $transitions = [];
        $preserved = [];
        foreach ($snapshot->children as $entry) {
            if (! $entry->changedByOperation) {
                continue;
            }
            $current = $currentById[$entry->businessId->value] ?? null;
            if ($current === null || $entry->appliedVersion === null ||
                $entry->appliedOperationId === null ||
                $current->kind !== $entry->kind || $current->state !== $entry->appliedState ||
                $current->version !== $entry->appliedVersion ||
                $current->lastLifecycleOperationId?->value !== $entry->appliedOperationId->value ||
                $current->parentCausationOperationId?->value !== $snapshot->operationId->value) {
                $preserved[] = $entry;

                continue;
            }
            $transitions[] = new BusinessLifecycleTransition(
                $current->id,
                $current->kind,
                $current->state,
                $entry->priorState,
                $current->version,
                CanonicalIdentifier::generate(),
                $snapshot->operationId,
            );
        }
        $restoredChildStates = [];
        foreach ($transitions as $transition) {
            $restoredChildStates[$transition->businessId->value] = $transition->to;
        }

        $mappingById = [];
        foreach ($currentMappings as $mapping) {
            if (! $mapping instanceof BusinessMappingRecord || isset($mappingById[$mapping->id->value])) {
                throw new InvalidArgumentException('Restoration mapping snapshot is invalid.');
            }
            $mappingById[$mapping->id->value] = $mapping;
        }
        $endpointById = [];
        foreach ($currentEndpoints as $endpoint) {
            if (! $endpoint instanceof BusinessMappingEndpoint || isset($endpointById[$endpoint->id->value])) {
                throw new InvalidArgumentException('Restoration endpoint snapshot is invalid.');
            }
            $endpointById[$endpoint->id->value] = $endpoint;
        }

        $mappingTransitions = [];
        $preservedMappings = [];
        foreach ($snapshot->mappings as $entry) {
            if (! $entry->changedByOperation) {
                continue;
            }
            $mapping = $mappingById[$entry->mappingId->value] ?? null;
            $distributor = $endpointById[$entry->distributorId->value] ?? null;
            $shop = $endpointById[$entry->shopId->value] ?? null;
            $distributorState = $distributor === null
                ? null
                : ($restoredChildStates[$distributor->id->value] ?? $distributor->state);
            $shopState = $shop === null ? null : ($restoredChildStates[$shop->id->value] ?? $shop->state);
            if ($mapping === null || $distributor === null || $shop === null || $entry->appliedVersion === null ||
                $entry->appliedOperationId === null || $mapping->state !== $entry->appliedState ||
                $mapping->version !== $entry->appliedVersion ||
                $mapping->lastLifecycleOperationId?->value !== $entry->appliedOperationId->value ||
                $mapping->parentCausationOperationId?->value !== $snapshot->operationId->value ||
                $mapping->pair->distributorId->value !== $entry->distributorId->value ||
                $mapping->pair->shopId->value !== $entry->shopId->value ||
                $mapping->expiresAt != $entry->expiresAt ||
                $distributor->kind !== BusinessKind::Distributor || $shop->kind !== BusinessKind::Shop ||
                $distributorState !== BusinessState::Active || $shopState !== BusinessState::Active ||
                ! $distributor->mappingEligible || ! $shop->mappingEligible) {
                $preservedMappings[] = $entry;

                continue;
            }
            $mappingTransitions[] = new BusinessMappingTransitionPlan(
                $mapping->id,
                $mapping->state,
                BusinessMappingState::Active,
                $mapping->version,
                CanonicalIdentifier::generate(),
                $actorReference,
                $reason,
                $effectiveAt,
                $snapshot->operationId,
            );
        }

        return new BusinessLifecycleRestorationPlan(
            $snapshot,
            $parentTransition,
            $transitions,
            $preserved,
            $mappingTransitions,
            $preservedMappings,
            $actorReference,
            $reason,
            $approvalReference,
            $effectiveAt,
        );
    }

    private static function cascadedState(BusinessState $child, BusinessState $parent): BusinessState
    {
        if ($parent === BusinessState::Suspended) {
            return $child === BusinessState::Active ? BusinessState::Suspended : $child;
        }

        return in_array($child, [BusinessState::Deactivated, BusinessState::Closed], true)
            ? $child
            : BusinessState::Deactivated;
    }

    private static function requireOperationEvidence(
        string $actorReference,
        string $reason,
        CanonicalIdentifier $operationId,
    ): void {
        if (trim($actorReference) === '' || trim($reason) === '' || $operationId->value === '') {
            throw new InvalidArgumentException('Lifecycle operation evidence is incomplete.');
        }
    }
}
