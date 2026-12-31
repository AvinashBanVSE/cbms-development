<?php

declare(strict_types=1);

namespace App\Application\BusinessRelationships;

use App\Domain\BusinessRelationships\BusinessMappingCreationPlan;
use App\Domain\BusinessRelationships\BusinessMappingRecord;
use App\Domain\BusinessRelationships\BusinessMappingTransitionPlan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Transaction-bound persistence step for an already admitted mapping operation. */
final class BusinessMappingWriter
{
    /** Persist a new Pending request; unique pair enforcement is authoritative in PostgreSQL. */
    public function create(BusinessMappingCreationPlan $plan): BusinessMappingRecord
    {
        $this->requireOperationTransaction();
        $mapping = $plan->mapping;
        DB::table('business_mappings')->insert([
            'id' => $mapping->id->value,
            'distributor_id' => $mapping->pair->distributorId->value,
            'shop_id' => $mapping->pair->shopId->value,
            'initiator_id' => $mapping->initiatorId->value,
            'recipient_id' => $mapping->recipientId->value,
            'state' => $mapping->state->value,
            'expires_at' => $mapping->expiresAt,
            'version' => $mapping->version,
            'lifecycle_operation_id' => $plan->operationId->value,
            'lifecycle_actor' => $plan->actorReference,
            'lifecycle_reason' => $plan->reason,
            'lifecycle_effective_at' => $plan->effectiveAt,
            'created_at' => $plan->effectiveAt,
            'updated_at' => $plan->effectiveAt,
        ]);

        return $mapping;
    }

    /** Apply one optimistic state write; the database trigger appends immutable mapping history. */
    public function transition(BusinessMappingTransitionPlan $plan): void
    {
        $this->requireOperationTransaction();
        $updated = DB::table('business_mappings')
            ->where('id', $plan->mappingId->value)
            ->where('state', $plan->from->value)
            ->where('version', $plan->expectedVersion)
            ->update([
                'state' => $plan->to->value,
                'version' => $plan->expectedVersion + 1,
                'lifecycle_operation_id' => $plan->operationId->value,
                'lifecycle_actor' => $plan->actorReference,
                'lifecycle_reason' => $plan->reason,
                'lifecycle_effective_at' => $plan->effectiveAt,
                'parent_causation_operation_id' => $plan->parentCausationOperationId?->value,
                'updated_at' => $plan->effectiveAt,
            ]);

        if ($updated !== 1) {
            throw new InvalidArgumentException('Mapping lifecycle state or version changed before commit.');
        }
    }

    private function requireOperationTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Mapping persistence requires the owning operation transaction.');
        }
    }
}
