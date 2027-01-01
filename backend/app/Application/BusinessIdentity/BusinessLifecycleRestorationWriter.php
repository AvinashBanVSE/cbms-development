<?php

declare(strict_types=1);

namespace App\Application\BusinessIdentity;

use App\Application\BusinessRelationships\BusinessMappingWriter;
use App\Domain\BusinessIdentity\BusinessLifecycleRestorationPlan;
use App\Domain\BusinessRelationships\BusinessMappingState;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/** Persists an exact-snapshot restoration inside its already admitted operation transaction. */
final class BusinessLifecycleRestorationWriter
{
    public function __construct(private readonly BusinessMappingWriter $mappings) {}

    public function apply(BusinessLifecycleRestorationPlan $plan): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Lifecycle restoration requires the owning operation transaction.');
        }

        DB::transaction(function () use ($plan): void {
            $snapshot = $plan->snapshot;
            $parentTransition = $plan->parentTransition;
            if ($parentTransition->businessId->value !== $snapshot->parentOrganizationId->value ||
                $parentTransition->from !== $snapshot->parentAppliedState ||
                $parentTransition->to !== $snapshot->parentPriorState ||
                $parentTransition->expectedVersion !== $snapshot->parentAppliedVersion ||
                $parentTransition->parentCausationOperationId?->value !== $snapshot->operationId->value ||
                $parentTransition->operationId->value === $snapshot->operationId->value ||
                ! $parentTransition->from->permits($parentTransition->to) ||
                $plan->actorReference === '' || trim($plan->reason) === '') {
                throw new InvalidArgumentException('Restoration parent transition does not match exact cascade evidence.');
            }

            $parent = DB::table('business_entities')->where('id', $snapshot->parentOrganizationId->value)
                ->lockForUpdate()->first();
            if (! $parent instanceof stdClass || $this->string($parent, 'kind') !== 'organization' ||
                $this->string($parent, 'state') !== $snapshot->parentAppliedState->value ||
                $this->integer($parent, 'version') !== $snapshot->parentAppliedVersion ||
                $this->string($parent, 'lifecycle_operation_id') !== $snapshot->operationId->value) {
                throw new InvalidArgumentException('Parent no longer matches the exact cascade snapshot.');
            }

            $childRows = DB::table('business_entities')->where('parent_organization_id', $snapshot->parentOrganizationId->value)
                ->orderBy('id')->lockForUpdate()->get();
            $children = $this->index($childRows);
            $entries = [];
            foreach ($snapshot->children as $entry) {
                if (isset($entries[$entry->businessId->value])) {
                    throw new InvalidArgumentException('Restoration snapshot contains duplicate children.');
                }
                $entries[$entry->businessId->value] = $entry;
            }
            ksort($entries);
            if (array_keys($children) !== array_keys($entries)) {
                throw new InvalidArgumentException('Restoration snapshot does not contain the exact locked child set.');
            }
            $transitions = [];
            foreach ($plan->transitions as $transition) {
                $id = $transition->businessId->value;
                $entry = $entries[$id] ?? null;
                $row = $children[$id] ?? null;
                if ($entry === null || ! $row instanceof stdClass || isset($transitions[$id]) || ! $entry->changedByOperation ||
                    $entry->appliedVersion === null || $entry->appliedOperationId === null ||
                    $transition->from !== $entry->appliedState || $transition->to !== $entry->priorState ||
                    $transition->expectedVersion !== $entry->appliedVersion ||
                    $transition->parentCausationOperationId?->value !== $snapshot->operationId->value ||
                    $this->string($row, 'state') !== $entry->appliedState->value ||
                    $this->integer($row, 'version') !== $entry->appliedVersion ||
                    $this->string($row, 'lifecycle_operation_id') !== $entry->appliedOperationId->value ||
                    $this->string($row, 'parent_causation_operation_id') !== $snapshot->operationId->value) {
                    throw new InvalidArgumentException('Child restoration does not match its exact recorded transition.');
                }
                $transitions[$id] = $transition;
            }
            foreach ($entries as $id => $entry) {
                $row = $children[$id];
                if ($this->string($row, 'kind') !== $entry->kind->value ||
                    $this->string($row, 'parent_organization_id') !== $entry->parentOrganizationId->value) {
                    throw new InvalidArgumentException('Restoration child identity differs from its exact snapshot.');
                }
                if ($entry->changedByOperation && ! isset($transitions[$id]) &&
                    $entry->appliedVersion !== null && $entry->appliedOperationId !== null &&
                    $this->string($row, 'state') === $entry->appliedState->value &&
                    $this->integer($row, 'version') === $entry->appliedVersion &&
                    $this->string($row, 'lifecycle_operation_id') === $entry->appliedOperationId->value &&
                    $this->string($row, 'parent_causation_operation_id') === $snapshot->operationId->value) {
                    throw new InvalidArgumentException('Restoration omits a child that still matches its cascade transition.');
                }
            }
            $childIds = array_keys($children);
            $mappingRows = DB::table('business_mappings')->where(function (Builder $query) use ($childIds): void {
                $query->whereIn('distributor_id', $childIds)->orWhereIn('shop_id', $childIds);
            })->orderBy('id')->lockForUpdate()->get();
            $mappings = $this->index($mappingRows);
            $mappingEntries = [];
            foreach ($snapshot->mappings as $entry) {
                if (isset($mappingEntries[$entry->mappingId->value])) {
                    throw new InvalidArgumentException('Restoration snapshot contains duplicate mappings.');
                }
                $mappingEntries[$entry->mappingId->value] = $entry;
            }
            ksort($mappingEntries);
            if (array_keys($mappings) !== array_keys($mappingEntries)) {
                throw new InvalidArgumentException('Restoration snapshot does not contain the exact locked mapping set.');
            }
            $mappingTransitions = [];
            foreach ($plan->mappingTransitions as $transition) {
                $id = $transition->mappingId->value;
                $entry = $mappingEntries[$id] ?? null;
                $row = $mappings[$id] ?? null;
                if ($entry === null || ! $entry->changedByOperation || $entry->appliedVersion === null ||
                    $entry->appliedOperationId === null || $transition->from !== BusinessMappingState::Deactivated ||
                    $transition->to !== BusinessMappingState::Active || $transition->expectedVersion !== $entry->appliedVersion ||
                    $transition->parentCausationOperationId?->value !== $snapshot->operationId->value ||
                    ! $row instanceof stdClass || $this->string($row, 'state') !== $entry->appliedState->value ||
                    $this->integer($row, 'version') !== $entry->appliedVersion ||
                    $this->string($row, 'distributor_id') !== $entry->distributorId->value ||
                    $this->string($row, 'shop_id') !== $entry->shopId->value ||
                    $this->timestampKey($row->expires_at ?? null) !== $entry->expiresAt->format('U.u') ||
                    $this->string($row, 'lifecycle_operation_id') !== $entry->appliedOperationId->value ||
                    $this->string($row, 'parent_causation_operation_id') !== $snapshot->operationId->value ||
                    $transition->actorReference !== $plan->actorReference || $transition->reason !== $plan->reason ||
                    $transition->effectiveAt != $plan->effectiveAt ||
                    isset($mappingTransitions[$id])) {
                    throw new InvalidArgumentException('Mapping restoration does not match its exact recorded transition.');
                }
                $mappingTransitions[$id] = $transition;
            }
            foreach ($mappingEntries as $id => $entry) {
                $row = $mappings[$id];
                if ($entry->changedByOperation && $entry->appliedVersion !== null && $entry->appliedOperationId !== null &&
                    $this->string($row, 'state') === $entry->appliedState->value &&
                    $this->integer($row, 'version') === $entry->appliedVersion &&
                    $this->string($row, 'distributor_id') === $entry->distributorId->value &&
                    $this->string($row, 'shop_id') === $entry->shopId->value &&
                    $this->timestampKey($row->expires_at ?? null) === $entry->expiresAt->format('U.u') &&
                    $this->string($row, 'lifecycle_operation_id') === $entry->appliedOperationId->value &&
                    $this->string($row, 'parent_causation_operation_id') === $snapshot->operationId->value &&
                    ! isset($mappingTransitions[$id])) {
                    throw new InvalidArgumentException('Restoration omits a Mapping that still matches its cascade transition.');
                }
            }

            $recorded = DB::selectOne('SELECT clock_timestamp() AS recorded_at');
            if (! $recorded instanceof stdClass || ! is_string($recorded->recorded_at ?? null)) {
                throw new InvalidArgumentException('Database did not provide a restoration recorded time.');
            }
            DB::table('business_lifecycle_cascade_restorations')->insert([
                'restore_operation_id' => $parentTransition->operationId->value,
                'original_operation_id' => $snapshot->operationId->value,
                'snapshot_id' => $snapshot->snapshotId->value,
                'parent_organization_id' => $snapshot->parentOrganizationId->value,
                'prior_state' => $parentTransition->from->value,
                'prior_version' => $parentTransition->expectedVersion,
                'applied_state' => $parentTransition->to->value,
                'applied_version' => $parentTransition->expectedVersion + 1,
                'actor_reference' => $plan->actorReference,
                'reason' => $plan->reason,
                'approval_reference' => $plan->approvalReference,
                'effective_at' => $plan->effectiveAt,
                'recorded_at' => $recorded->recorded_at,
            ]);

            DB::statement('SET CONSTRAINTS business_lifecycle_restoration_history_fk,
                business_lifecycle_history_snapshot_fk, business_entity_parent_causation_fk,
                business_history_parent_causation_fk, business_mapping_parent_causation_fk,
                business_mapping_history_parent_causation_fk DEFERRED');
            foreach ($transitions as $id => $transition) {
                $updated = DB::table('business_entities')->where('id', $id)->where('state', $transition->from->value)
                    ->where('version', $transition->expectedVersion)->update([
                        'state' => $transition->to->value,
                        'version' => $transition->expectedVersion + 1,
                        'lifecycle_operation_id' => $transition->operationId->value,
                        'lifecycle_actor' => $plan->actorReference,
                        'lifecycle_reason' => $plan->reason,
                        'lifecycle_approval_reference' => $plan->approvalReference,
                        'lifecycle_effective_at' => $plan->effectiveAt,
                        'parent_causation_operation_id' => $snapshot->operationId->value,
                        'updated_at' => $plan->effectiveAt,
                    ]);
                if ($updated !== 1) {
                    throw new InvalidArgumentException('Child restoration lost its locked version.');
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
                    'lifecycle_actor' => $plan->actorReference,
                    'lifecycle_reason' => $plan->reason,
                    'lifecycle_approval_reference' => $plan->approvalReference,
                    'lifecycle_effective_at' => $plan->effectiveAt,
                    'parent_causation_operation_id' => $snapshot->operationId->value,
                    'updated_at' => $plan->effectiveAt,
                ]);
            if ($updated !== 1) {
                throw new InvalidArgumentException('Parent restoration lost its locked version.');
            }
        });
    }

    /**
     * @param  iterable<mixed>  $rows
     * @return array<string, stdClass>
     */
    private function index(iterable $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            if (! $row instanceof stdClass || ! is_string($row->id ?? null) || isset($indexed[$row->id])) {
                throw new InvalidArgumentException('Locked restoration child identity is invalid.');
            }
            $indexed[$row->id] = $row;
        }
        ksort($indexed);

        return $indexed;
    }

    private function string(stdClass $row, string $column): string
    {
        $value = $row->{$column} ?? null;
        if (! is_string($value)) {
            throw new InvalidArgumentException('Locked lifecycle row has invalid '.$column.'.');
        }

        return $value;
    }

    private function integer(stdClass $row, string $column): int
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
}
