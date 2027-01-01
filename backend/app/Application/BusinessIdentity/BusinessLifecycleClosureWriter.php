<?php

declare(strict_types=1);

namespace App\Application\BusinessIdentity;

use App\Application\BusinessRelationships\BusinessMappingWriter;
use App\Application\DataProtection\ClearanceDependencyLifecycle;
use App\Domain\BusinessIdentity\BusinessLifecycleClosurePlan;
use App\Domain\BusinessIdentity\BusinessState;
use App\Domain\BusinessRelationships\BusinessMappingState;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/** Persists one admitted unit closure and its independent active-mapping effects atomically. */
final class BusinessLifecycleClosureWriter
{
    public function __construct(private readonly BusinessMappingWriter $mappings) {}

    public function apply(BusinessLifecycleClosurePlan $plan): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Business closure requires the owning operation transaction.');
        }

        DB::transaction(function () use ($plan): void {
            $transition = $plan->transition;
            if (! $transition->kind->isUnit() || ! $transition->from->permits(BusinessState::Closed) ||
                $transition->to !== BusinessState::Closed || trim($plan->actorReference) === '' ||
                trim($plan->reason) === '' || ! $plan->readinessEvidence->passesFor(
                    $transition->businessId,
                    $transition->operationId,
                    $transition->expectedVersion,
                    $plan->effectiveAt,
                    $plan->approvalReference,
                )) {
                throw new InvalidArgumentException('Business closure evidence or target is invalid.');
            }
            SecurityChangeFence::acquire();
            $entity = DB::table('business_entities')->where('id', $transition->businessId->value)
                ->lockForUpdate()->first();
            if (! $entity instanceof stdClass || $this->string($entity, 'kind') !== $transition->kind->value ||
                $this->string($entity, 'state') !== $transition->from->value ||
                $this->integer($entity, 'version') !== $transition->expectedVersion ||
                $this->string($entity, 'parent_organization_id') !== $plan->parentOrganizationId->value) {
                throw new InvalidArgumentException('Business lifecycle state or version changed before closure.');
            }

            $rows = DB::table('business_mappings')->where(function (Builder $query) use ($transition): void {
                $query->where('distributor_id', $transition->businessId->value)
                    ->orWhere('shop_id', $transition->businessId->value);
            })->orderBy('id')->lockForUpdate()->get();
            $current = [];
            foreach ($rows as $row) {
                if (! is_string($row->id ?? null) || isset($current[$row->id])) {
                    throw new InvalidArgumentException('Locked Business mapping identity is invalid.');
                }
                $current[$row->id] = $row;
            }
            ksort($current);
            $planned = [];
            foreach ($plan->mappingTransitions as $mappingTransition) {
                $id = $mappingTransition->mappingId->value;
                $row = $current[$id] ?? null;
                if (isset($planned[$id]) || ! $row instanceof stdClass ||
                    $mappingTransition->from !== BusinessMappingState::Active ||
                    $mappingTransition->to !== BusinessMappingState::Deactivated ||
                    $mappingTransition->parentCausationOperationId !== null ||
                    $mappingTransition->actorReference !== $plan->actorReference ||
                    $mappingTransition->reason !== $plan->reason || $mappingTransition->effectiveAt != $plan->effectiveAt ||
                    $this->string($row, 'state') !== BusinessMappingState::Active->value ||
                    $this->integer($row, 'version') !== $mappingTransition->expectedVersion ||
                    ($this->string($row, 'distributor_id') !== $transition->businessId->value &&
                        $this->string($row, 'shop_id') !== $transition->businessId->value)) {
                    throw new InvalidArgumentException('Mapping closure effect is stale or unrelated.');
                }
                $planned[$id] = $mappingTransition;
            }
            foreach ($current as $id => $row) {
                if ($this->string($row, 'state') === BusinessMappingState::Active->value && ! isset($planned[$id])) {
                    throw new InvalidArgumentException('Closure is missing an active mapping deactivation effect.');
                }
            }

            $updated = DB::table('business_entities')->where('id', $transition->businessId->value)
                ->where('state', $transition->from->value)->where('version', $transition->expectedVersion)
                ->update([
                    'state' => 'Closed',
                    'version' => $transition->expectedVersion + 1,
                    'lifecycle_operation_id' => $transition->operationId->value,
                    'lifecycle_actor' => $plan->actorReference,
                    'lifecycle_reason' => $plan->reason,
                    'lifecycle_approval_reference' => $plan->approvalReference,
                    'lifecycle_effective_at' => $plan->effectiveAt,
                    'parent_causation_operation_id' => null,
                    'updated_at' => $plan->effectiveAt,
                ]);
            if ($updated !== 1) {
                throw new InvalidArgumentException('Business closure lost its locked version.');
            }
            ClearanceDependencyLifecycle::businessClosed(
                $transition->businessId,
                $transition->expectedVersion + 1,
                $transition->operationId->value,
            );
            foreach ($planned as $mappingTransition) {
                $this->mappings->transition($mappingTransition);
            }
        });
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
}
