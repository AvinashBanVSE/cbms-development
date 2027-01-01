<?php

declare(strict_types=1);

namespace App\Application\BusinessIdentity;

use App\Application\DataProtection\ClearanceDependencyLifecycle;
use App\Domain\BusinessIdentity\BusinessLifecycleOrganizationClosurePlan;
use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/** Persists an admitted Organization closure after locking and revalidating every direct child. */
final class BusinessLifecycleOrganizationClosureWriter
{
    public function apply(BusinessLifecycleOrganizationClosurePlan $plan): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Organization closure requires the owning operation transaction.');
        }

        DB::transaction(function () use ($plan): void {
            $transition = $plan->transition;
            if ($transition->kind->value !== 'organization' || $transition->to !== BusinessState::Closed ||
                ! $transition->from->permits(BusinessState::Closed) || trim($plan->actorReference) === '' ||
                trim($plan->reason) === '' || ! $plan->readinessEvidence->passesFor(
                    $transition->businessId,
                    $transition->operationId,
                    $transition->expectedVersion,
                    $plan->effectiveAt,
                    $plan->approvalReference,
                )) {
                throw new InvalidArgumentException('Organization closure evidence or target is invalid.');
            }
            SecurityChangeFence::acquire();
            $parent = DB::table('business_entities')->where('id', $transition->businessId->value)
                ->lockForUpdate()->first();
            if (! $parent instanceof stdClass || $this->string($parent, 'kind') !== 'organization' ||
                ($parent->parent_organization_id ?? null) !== null ||
                $this->string($parent, 'state') !== $transition->from->value ||
                $this->integer($parent, 'version') !== $transition->expectedVersion) {
                throw new InvalidArgumentException('Organization lifecycle state or version changed before closure.');
            }

            $rows = DB::table('business_entities')->where('parent_organization_id', $transition->businessId->value)
                ->orderBy('id')->lockForUpdate()->get();
            $current = [];
            foreach ($rows as $row) {
                if (! is_string($row->id ?? null) || isset($current[$row->id])) {
                    throw new InvalidArgumentException('Locked Organization child identity is invalid.');
                }
                $current[$row->id] = $row;
            }
            ksort($current);
            $planned = [];
            foreach ($plan->children as $child) {
                if (isset($planned[$child->id->value])) {
                    throw new InvalidArgumentException('Organization closure plan contains duplicate children.');
                }
                $planned[$child->id->value] = $child;
            }
            ksort($planned);
            if (array_keys($current) !== array_keys($planned)) {
                throw new InvalidArgumentException('Organization closure plan does not contain the exact locked child set.');
            }
            foreach ($planned as $businessId => $child) {
                $row = $current[$businessId];
                if ($child->parentOrganizationId?->value !== $transition->businessId->value ||
                    $child->state !== BusinessState::Closed || $this->string($row, 'kind') !== $child->kind->value ||
                    $this->string($row, 'parent_organization_id') !== $transition->businessId->value ||
                    $this->string($row, 'state') !== BusinessState::Closed->value ||
                    $this->integer($row, 'version') !== $child->version ||
                    $this->nullableString($row, 'lifecycle_operation_id') !== $child->lastLifecycleOperationId?->value ||
                    $this->nullableString($row, 'parent_causation_operation_id') !== $child->parentCausationOperationId?->value) {
                    throw new InvalidArgumentException('Organization closure requires unchanged individually Closed children.');
                }
            }

            $updated = DB::table('business_entities')->where('id', $transition->businessId->value)
                ->where('state', $transition->from->value)->where('version', $transition->expectedVersion)
                ->update([
                    'state' => BusinessState::Closed->value,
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
                throw new InvalidArgumentException('Organization closure lost its locked version.');
            }
            ClearanceDependencyLifecycle::businessClosed(
                $transition->businessId,
                $transition->expectedVersion + 1,
                $transition->operationId->value,
            );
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

    private function nullableString(stdClass $row, string $column): ?string
    {
        $value = $row->{$column} ?? null;
        if ($value !== null && ! is_string($value)) {
            throw new InvalidArgumentException('Locked lifecycle row has invalid '.$column.'.');
        }

        return $value;
    }
}
