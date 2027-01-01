<?php

declare(strict_types=1);

namespace App\Application\BusinessIdentity;

use App\Application\DataProtection\ClearanceDependencyLifecycle;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Domain\BusinessIdentity\BusinessLifecycleProviderTransitionPlan;
use App\Domain\BusinessIdentity\BusinessState;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use stdClass;

/** Persists one admitted Provider transition without mutating Customer Organizations or their relationships. */
final class BusinessLifecycleProviderWriter
{
    public function apply(BusinessLifecycleProviderTransitionPlan $plan): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Sub-Portal lifecycle change requires the owning operation transaction.');
        }

        DB::transaction(function () use ($plan): void {
            $transition = $plan->transition;
            if ($transition->kind !== BusinessKind::Provider || $transition->to === $transition->from ||
                ! $transition->from->permits($transition->to) || trim($plan->actorReference) === '' ||
                trim($plan->reason) === '') {
                throw new InvalidArgumentException('Sub-Portal lifecycle operation is invalid.');
            }
            if ($transition->to === BusinessState::Closed) {
                SecurityChangeFence::acquire();
            }

            $provider = DB::table('business_entities')->where('id', $transition->businessId->value)
                ->lockForUpdate()->first();
            if (! $provider instanceof stdClass || $this->string($provider, 'kind') !== BusinessKind::Provider->value ||
                ($provider->parent_organization_id ?? null) !== null ||
                $this->string($provider, 'state') !== $transition->from->value ||
                $this->integer($provider, 'version') !== $transition->expectedVersion ||
                $this->nullableString($provider, 'lifecycle_operation_id') !== $plan->expectedLifecycleOperationId?->value ||
                $this->nullableString($provider, 'parent_causation_operation_id') !== null) {
                throw new InvalidArgumentException('Sub-Portal lifecycle state or version changed before transition.');
            }

            $updated = DB::table('business_entities')->where('id', $transition->businessId->value)
                ->where('state', $transition->from->value)->where('version', $transition->expectedVersion)
                ->update([
                    'state' => $transition->to->value,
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
                throw new InvalidArgumentException('Sub-Portal lifecycle transition lost its locked version.');
            }
            if ($transition->to === BusinessState::Closed) {
                ClearanceDependencyLifecycle::businessClosed(
                    $transition->businessId,
                    $transition->expectedVersion + 1,
                    $transition->operationId->value,
                );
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

    private function nullableString(stdClass $row, string $column): ?string
    {
        $value = $row->{$column} ?? null;
        if ($value !== null && ! is_string($value)) {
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
