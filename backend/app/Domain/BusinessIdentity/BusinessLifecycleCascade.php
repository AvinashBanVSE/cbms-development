<?php

declare(strict_types=1);

namespace App\Domain\BusinessIdentity;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Plans exact Organization cascades and causation-checked child restoration. */
final class BusinessLifecycleCascade
{
    /** @param list<BusinessLifecycleEntityVersion> $children */
    public static function restrictChildren(
        BusinessLifecycleEntityVersion $parent,
        array $children,
        BusinessState $nextParentState,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
        ?string $approvalReference,
        DateTimeImmutable $effectiveAt,
    ): BusinessLifecycleCascadePlan {
        if ($parent->kind !== BusinessKind::Organization || ! in_array($nextParentState, [
            BusinessState::Suspended,
            BusinessState::Deactivated,
        ], true) || ! $parent->state->permits($nextParentState)) {
            throw new InvalidArgumentException('Parent lifecycle operation is not permitted.');
        }
        self::requireOperationEvidence($actorReference, $reason, $operationId);

        $seen = [$parent->id->value => true];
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

            $nextChildState = self::cascadedState($child->state, $nextParentState);
            $changed = $nextChildState !== $child->state;
            $entries[] = new BusinessLifecycleSnapshotEntry(
                $child->id,
                $child->kind,
                $parent->id,
                $child->state,
                $child->version,
                $nextChildState,
                $changed ? $child->version + 1 : null,
                $changed,
            );
            if ($changed) {
                $transitions[] = new BusinessLifecycleTransition(
                    $child->id,
                    $child->kind,
                    $child->state,
                    $nextChildState,
                    $child->version,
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
        );

        return new BusinessLifecycleCascadePlan($snapshot, $transitions);
    }

    /**
     * Restore only children still at the exact state, version, and causation recorded by the snapshot.
     * Independently changed children are returned in preservedEntries and receive no transition.
     *
     * @param  list<BusinessLifecycleEntityVersion>  $currentChildren
     */
    public static function restoreChildren(
        BusinessLifecycleEntityVersion $parent,
        array $currentChildren,
        BusinessLifecycleOperationSnapshot $snapshot,
        CanonicalIdentifier $restoreOperationId,
    ): BusinessLifecycleRestorationPlan {
        if ($parent->kind !== BusinessKind::Organization ||
            $parent->id->value !== $snapshot->parentOrganizationId->value ||
            $parent->state !== BusinessState::Active ||
            $parent->lastLifecycleOperationId?->value !== $restoreOperationId->value ||
            $parent->version <= $snapshot->parentAppliedVersion ||
            $restoreOperationId->value === $snapshot->operationId->value) {
            throw new InvalidArgumentException('Lifecycle restoration does not match an active exact Parent operation.');
        }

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
                $current->kind !== $entry->kind || $current->state !== $entry->appliedState ||
                $current->version !== $entry->appliedVersion ||
                $current->lastLifecycleOperationId?->value !== $snapshot->operationId->value) {
                $preserved[] = $entry;

                continue;
            }
            $transitions[] = new BusinessLifecycleTransition(
                $current->id,
                $current->kind,
                $current->state,
                $entry->priorState,
                $current->version,
                $restoreOperationId,
            );
        }

        return new BusinessLifecycleRestorationPlan($snapshot, $transitions, $preserved);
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
