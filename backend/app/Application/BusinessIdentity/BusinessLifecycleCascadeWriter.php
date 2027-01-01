<?php

declare(strict_types=1);

namespace App\Application\BusinessIdentity;

use App\Application\BusinessRelationships\BusinessMappingWriter;
use App\Domain\BusinessIdentity\BusinessLifecycleCascadePlan;
use App\Domain\BusinessIdentity\BusinessLifecycleMappingSnapshotEntry;
use App\Domain\BusinessIdentity\BusinessLifecycleSnapshotEntry;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/** Persists one complete Parent-Caused Cascade in its admitted operation transaction. */
final class BusinessLifecycleCascadeWriter
{
    public function __construct(private readonly BusinessMappingWriter $mappings) {}

    public function apply(BusinessLifecycleCascadePlan $plan): void
    {
        $this->requireOperationTransaction();
        DB::transaction(function () use ($plan): void {
            $snapshot = $plan->snapshot;
            $parentTransition = $plan->transitions[0] ?? null;
            if ($parentTransition === null || $parentTransition->businessId->value !== $snapshot->parentOrganizationId->value ||
                $parentTransition->operationId->value !== $snapshot->operationId->value ||
                $parentTransition->from !== $snapshot->parentPriorState || $parentTransition->to !== $snapshot->parentAppliedState ||
                $parentTransition->expectedVersion !== $snapshot->parentPriorVersion) {
                throw new InvalidArgumentException('Cascade parent transition does not match its immutable snapshot.');
            }

            $parent = DB::table('business_entities')->where('id', $snapshot->parentOrganizationId->value)
                ->lockForUpdate()->first();
            if ($parent === null || $this->rowString($parent, 'kind') !== 'organization' ||
                $this->rowString($parent, 'state') !== $snapshot->parentPriorState->value ||
                $this->rowInteger($parent, 'version') !== $snapshot->parentPriorVersion) {
                throw new InvalidArgumentException('Parent lifecycle state or version changed before cascade.');
            }

            $children = DB::table('business_entities')->where('parent_organization_id', $snapshot->parentOrganizationId->value)
                ->orderBy('id')->lockForUpdate()->get();
            $childrenById = $this->indexRows($children);
            $childEntries = $this->indexChildren($snapshot->children);
            if (array_keys($childrenById) !== array_keys($childEntries)) {
                throw new InvalidArgumentException('Cascade snapshot does not contain the exact locked Parent child set.');
            }
            foreach ($childEntries as $businessId => $entry) {
                $current = $childrenById[$businessId];
                if ($this->rowString($current, 'kind') !== $entry->kind->value ||
                    $this->rowString($current, 'parent_organization_id') !== $entry->parentOrganizationId->value ||
                    $this->rowString($current, 'state') !== $entry->priorState->value ||
                    $this->rowInteger($current, 'version') !== $entry->priorVersion) {
                    throw new InvalidArgumentException('A direct child changed after cascade planning.');
                }
            }

            $childIds = array_keys($childrenById);
            $mappings = DB::table('business_mappings')->where(function (Builder $query) use ($childIds): void {
                $query->whereIn('distributor_id', $childIds)->orWhereIn('shop_id', $childIds);
            })->orderBy('id')->lockForUpdate()->get();
            $mappingRows = $this->indexRows($mappings);
            $mappingEntries = $this->indexMappings($snapshot->mappings);
            if (array_keys($mappingRows) !== array_keys($mappingEntries)) {
                throw new InvalidArgumentException('Cascade snapshot does not contain the exact locked Mapping set.');
            }
            foreach ($mappingEntries as $mappingId => $entry) {
                $current = $mappingRows[$mappingId];
                if ($this->rowString($current, 'distributor_id') !== $entry->distributorId->value ||
                    $this->rowString($current, 'shop_id') !== $entry->shopId->value ||
                    $this->rowString($current, 'state') !== $entry->priorState->value ||
                    $this->rowInteger($current, 'version') !== $entry->priorVersion ||
                    $this->timestampKey($current->expires_at ?? null) !== $entry->expiresAt->format('U.u')) {
                    throw new InvalidArgumentException('A Mapping changed after cascade planning.');
                }
            }

            $childTransitions = [];
            foreach (array_slice($plan->transitions, 1) as $transition) {
                if (isset($childTransitions[$transition->businessId->value])) {
                    throw new InvalidArgumentException('Cascade contains duplicate child lifecycle writes.');
                }
                $entry = $childEntries[$transition->businessId->value] ?? null;
                if ($entry === null || ! $entry->changedByOperation || $transition->parentCausationOperationId?->value !== $snapshot->operationId->value ||
                    $transition->from !== $entry->priorState || $transition->to !== $entry->appliedState ||
                    $transition->expectedVersion !== $entry->priorVersion ||
                    $transition->operationId->value !== $entry->appliedOperationId?->value) {
                    throw new InvalidArgumentException('Cascade child write does not match its snapshot.');
                }
                $childTransitions[$transition->businessId->value] = $transition;
            }
            foreach ($childEntries as $businessId => $entry) {
                if ($entry->changedByOperation !== isset($childTransitions[$businessId])) {
                    throw new InvalidArgumentException('Cascade child write set is incomplete.');
                }
            }

            $mappingTransitions = [];
            foreach ($plan->mappingTransitions as $transition) {
                if (isset($mappingTransitions[$transition->mappingId->value])) {
                    throw new InvalidArgumentException('Cascade contains duplicate Mapping lifecycle writes.');
                }
                $entry = $mappingEntries[$transition->mappingId->value] ?? null;
                if ($entry === null || ! $entry->changedByOperation || $transition->parentCausationOperationId?->value !== $snapshot->operationId->value ||
                    $transition->from !== $entry->priorState || $transition->to !== $entry->appliedState ||
                    $transition->expectedVersion !== $entry->priorVersion ||
                    $transition->operationId->value !== $entry->appliedOperationId?->value ||
                    $transition->actorReference !== $snapshot->actorReference || $transition->reason !== $snapshot->reason ||
                    $transition->effectiveAt != $snapshot->effectiveAt) {
                    throw new InvalidArgumentException('Cascade Mapping write does not match its snapshot.');
                }
                $mappingTransitions[$transition->mappingId->value] = $transition;
            }
            foreach ($mappingEntries as $mappingId => $entry) {
                if ($entry->changedByOperation !== isset($mappingTransitions[$mappingId])) {
                    throw new InvalidArgumentException('Cascade Mapping write set is incomplete.');
                }
            }

            DB::statement('SET CONSTRAINTS business_lifecycle_cascade_snapshot_operation_fk,
            business_lifecycle_history_snapshot_fk, business_lifecycle_cascade_child_event_fk,
            business_lifecycle_cascade_mapping_event_fk, business_entity_parent_causation_fk,
            business_history_parent_causation_fk, business_mapping_parent_causation_fk,
            business_mapping_history_parent_causation_fk, business_entity_parent_causation_exact,
            business_mapping_parent_causation_exact DEFERRED');
            $this->persistSnapshot($plan);
            foreach ($childTransitions as $businessId => $transition) {
                $updated = DB::table('business_entities')->where('id', $businessId)
                    ->where('state', $transition->from->value)->where('version', $transition->expectedVersion)
                    ->update([
                        'state' => $transition->to->value,
                        'version' => $transition->expectedVersion + 1,
                        'lifecycle_operation_id' => $transition->operationId->value,
                        'lifecycle_actor' => $snapshot->actorReference,
                        'lifecycle_reason' => $snapshot->reason,
                        'lifecycle_approval_reference' => $snapshot->approvalReference,
                        'lifecycle_effective_at' => $snapshot->effectiveAt,
                        'parent_causation_operation_id' => $snapshot->operationId->value,
                        'updated_at' => $snapshot->effectiveAt,
                    ]);
                if ($updated !== 1) {
                    throw new InvalidArgumentException('A child lifecycle write lost its locked version.');
                }
            }
            foreach ($mappingTransitions as $transition) {
                $this->mappings->transition($transition);
            }

            $updated = DB::table('business_entities')->where('id', $parentTransition->businessId->value)
                ->where('state', $parentTransition->from->value)->where('version', $parentTransition->expectedVersion)
                ->update([
                    'state' => $parentTransition->to->value,
                    'version' => $parentTransition->expectedVersion + 1,
                    'lifecycle_operation_id' => $parentTransition->operationId->value,
                    'lifecycle_actor' => $snapshot->actorReference,
                    'lifecycle_reason' => $snapshot->reason,
                    'lifecycle_approval_reference' => $snapshot->approvalReference,
                    'lifecycle_effective_at' => $snapshot->effectiveAt,
                    'parent_causation_operation_id' => null,
                    'updated_at' => $snapshot->effectiveAt,
                ]);
            if ($updated !== 1) {
                throw new InvalidArgumentException('Parent lifecycle write lost its locked version.');
            }
        });
    }

    private function persistSnapshot(BusinessLifecycleCascadePlan $plan): void
    {
        $snapshot = $plan->snapshot;
        $recordedAtRow = DB::selectOne('SELECT clock_timestamp() AS recorded_at');
        if (! $recordedAtRow instanceof stdClass || ! is_string($recordedAtRow->recorded_at ?? null)) {
            throw new InvalidArgumentException('Database did not provide a snapshot recorded time.');
        }
        $recordedAt = $this->rowString($recordedAtRow, 'recorded_at');
        DB::table('business_lifecycle_cascade_snapshots')->insert([
            'operation_id' => $snapshot->operationId->value,
            'snapshot_id' => $snapshot->snapshotId->value,
            'parent_organization_id' => $snapshot->parentOrganizationId->value,
            'prior_state' => $snapshot->parentPriorState->value,
            'prior_version' => $snapshot->parentPriorVersion,
            'applied_state' => $snapshot->parentAppliedState->value,
            'applied_version' => $snapshot->parentAppliedVersion,
            'actor_reference' => $snapshot->actorReference,
            'reason' => $snapshot->reason,
            'approval_reference' => $snapshot->approvalReference,
            'effective_at' => $snapshot->effectiveAt,
            'recorded_at' => $recordedAt,
        ]);
        foreach ($snapshot->children as $entry) {
            DB::table('business_lifecycle_cascade_children')->insert([
                'operation_id' => $snapshot->operationId->value,
                'snapshot_id' => $snapshot->snapshotId->value,
                'business_id' => $entry->businessId->value,
                'kind' => $entry->kind->value,
                'parent_organization_id' => $entry->parentOrganizationId->value,
                'prior_state' => $entry->priorState->value,
                'prior_version' => $entry->priorVersion,
                'applied_state' => $entry->appliedState->value,
                'applied_version' => $entry->appliedVersion,
                'applied_operation_id' => $entry->appliedOperationId?->value,
                'changed_by_operation' => $entry->changedByOperation,
            ]);
        }
        foreach ($snapshot->mappings as $entry) {
            DB::table('business_lifecycle_cascade_mappings')->insert([
                'operation_id' => $snapshot->operationId->value,
                'snapshot_id' => $snapshot->snapshotId->value,
                'mapping_id' => $entry->mappingId->value,
                'distributor_id' => $entry->distributorId->value,
                'shop_id' => $entry->shopId->value,
                'prior_state' => $entry->priorState->value,
                'prior_version' => $entry->priorVersion,
                'expires_at' => $entry->expiresAt,
                'applied_state' => $entry->appliedState->value,
                'applied_version' => $entry->appliedVersion,
                'applied_operation_id' => $entry->appliedOperationId?->value,
                'changed_by_operation' => $entry->changedByOperation,
            ]);
        }
    }

    /**
     * @param  list<BusinessLifecycleSnapshotEntry>  $entries
     * @return array<string, BusinessLifecycleSnapshotEntry>
     */
    private function indexChildren(array $entries): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if (isset($result[$entry->businessId->value])) {
                throw new InvalidArgumentException('Cascade snapshot contains duplicate children.');
            }
            $result[$entry->businessId->value] = $entry;
        }
        ksort($result);

        return $result;
    }

    /**
     * @param  list<BusinessLifecycleMappingSnapshotEntry>  $entries
     * @return array<string, BusinessLifecycleMappingSnapshotEntry>
     */
    private function indexMappings(array $entries): array
    {
        $result = [];
        foreach ($entries as $entry) {
            if (isset($result[$entry->mappingId->value])) {
                throw new InvalidArgumentException('Cascade snapshot contains duplicate Mappings.');
            }
            $result[$entry->mappingId->value] = $entry;
        }
        ksort($result);

        return $result;
    }

    /**
     * @param  iterable<mixed>  $rows
     * @return array<string, stdClass>
     */
    private function indexRows(iterable $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            if (! $row instanceof stdClass || ! is_string($row->id ?? null) || isset($indexed[$row->id])) {
                throw new InvalidArgumentException('Locked lifecycle row identity is invalid or duplicated.');
            }
            $indexed[$row->id] = $row;
        }
        ksort($indexed);

        return $indexed;
    }

    private function rowString(stdClass $row, string $column): string
    {
        $value = $row->{$column} ?? null;
        if (! is_string($value)) {
            throw new InvalidArgumentException('Locked lifecycle row has invalid '.$column.'.');
        }

        return $value;
    }

    private function rowInteger(stdClass $row, string $column): int
    {
        $value = $row->{$column} ?? null;
        if (! is_int($value) && (! is_string($value) || ! ctype_digit($value))) {
            throw new InvalidArgumentException('Locked lifecycle row has invalid '.$column.'.');
        }

        return (int) $value;
    }

    private function timestampKey(mixed $timestamp): string
    {
        if ($timestamp instanceof \DateTimeInterface) {
            return $timestamp->format('U.u');
        }
        if (! is_string($timestamp)) {
            throw new InvalidArgumentException('Locked Mapping expiry is invalid.');
        }

        return (new \DateTimeImmutable($timestamp))->format('U.u');
    }

    private function requireOperationTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Cascade persistence requires the owning operation transaction.');
        }
    }
}
