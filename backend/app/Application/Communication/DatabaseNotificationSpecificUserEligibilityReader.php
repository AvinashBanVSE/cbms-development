<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Database\DatabaseRow;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Resolves a named recipient only from current or occurrence-time account and context facts. */
final class DatabaseNotificationSpecificUserEligibilityReader implements NotificationSpecificUserEligibilityReader
{
    public function eligibleCandidate(
        string $accountReference,
        string $context,
        string $contextReference,
        string $purpose,
        string $eventTimeBasis,
        ?CarbonImmutable $occurredAt,
    ): ?NotificationRecipientCandidate {
        if (! in_array($eventTimeBasis, ['event', 'current_authorized'], true)
            || ($eventTimeBasis === 'event' && $occurredAt === null)
            || preg_match('/^[a-z][a-z0-9_.-]{0,99}$/D', $purpose) !== 1) {
            return null;
        }
        try {
            $account = CanonicalIdentifier::fromString($accountReference);
            $scope = CanonicalIdentifier::fromString($contextReference);
        } catch (InvalidArgumentException) {
            return null;
        }
        $at = $eventTimeBasis === 'event' ? $occurredAt->utc() : CarbonImmutable::now('UTC');
        $currentAccountFact = $this->activeAccountFact($account, 'current_authorized', CarbonImmutable::now('UTC'));
        if ($currentAccountFact === null) {
            return null;
        }
        $accountFact = $eventTimeBasis === 'event'
            ? $this->activeAccountFact($account, 'event', $at)
            : $currentAccountFact;
        if ($accountFact === null) {
            return null;
        }
        $bindingFact = $this->bindingFact($account, $context, $scope, $eventTimeBasis, $at);
        if ($bindingFact === null) {
            return null;
        }
        $evidenceReference = 'notification-eligibility.sha256:'.hash('sha256', implode("\0", [
            $account->value,
            $accountFact['operation_id'],
            (string) $accountFact['version'],
            $currentAccountFact['operation_id'],
            (string) $currentAccountFact['version'],
            $context,
            $scope->value,
            $purpose,
            $eventTimeBasis,
            $at->format('Y-m-d\TH:i:s.uP'),
            $bindingFact,
        ]));

        return new NotificationRecipientCandidate($account->value, $context, $scope->value, $evidenceReference);
    }

    /** @return array{operation_id:string,version:int}|null */
    private function activeAccountFact(
        CanonicalIdentifier $account,
        string $basis,
        CarbonImmutable $at,
    ): ?array {
        $row = DB::table('user_masters')->where('id', $account->value)
            ->first(['state', 'version', 'lifecycle_operation_id', 'created_at']);
        if ($row === null || CarbonImmutable::parse(DatabaseRow::string($row, 'created_at'))->greaterThan($at)) {
            return null;
        }
        if ($basis === 'current_authorized') {
            if (DatabaseRow::string($row, 'state') !== 'Active') {
                return null;
            }
            $operation = DatabaseRow::nullableString($row, 'lifecycle_operation_id');

            return $operation === null ? null : [
                'operation_id' => $operation,
                'version' => DatabaseRow::integer($row, 'version'),
            ];
        }

        $history = DB::table('user_account_history')->where('user_id', $account->value)
            ->where('effective_at', '<=', $at)->orderByDesc('effective_at')->orderByDesc('version')
            ->first(['operation_id', 'next_state', 'version']);
        if ($history === null || DatabaseRow::string($history, 'next_state') !== 'Active') {
            return null;
        }

        return [
            'operation_id' => DatabaseRow::string($history, 'operation_id'),
            'version' => DatabaseRow::integer($history, 'version'),
        ];
    }

    private function bindingFact(
        CanonicalIdentifier $account,
        string $context,
        CanonicalIdentifier $scope,
        string $basis,
        CarbonImmutable $at,
    ): ?string {
        if ($context === 'main') {
            $row = DB::table('main_account_bindings')->where('user_id', $account->value)
                ->where('portal_id', $scope->value)->first(['user_id', 'portal_id', 'created_at']);

            return $this->bindingCreatedBy($row, $at)
                ? 'main:'.$account->value.':'.$scope->value.':'.DatabaseRow::string($row, 'created_at') : null;
        }
        if ($context === 'provider' || $context === 'organization') {
            $table = $context === 'provider' ? 'provider_account_bindings' : 'customer_account_bindings';
            $column = $context === 'provider' ? 'provider_id' : 'organization_id';
            $row = DB::table($table.' as binding')->join('business_entities as entity', 'entity.id', '=', 'binding.'.$column)
                ->where('binding.user_id', $account->value)->where('binding.'.$column, $scope->value)
                ->where('entity.kind', $context)
                ->first(['binding.created_at', 'entity.id', 'entity.kind', 'entity.state', 'entity.version',
                    'entity.lifecycle_operation_id', 'entity.created_at as entity_created_at']);
            if (! $this->bindingCreatedBy($row, $at)) {
                return null;
            }
            $currentEntityFact = $this->businessEntityFact($row, 'current_authorized', CarbonImmutable::now('UTC'));
            $entityFact = $basis === 'event'
                ? $this->businessEntityFact($row, 'event', $at)
                : $currentEntityFact;

            return $currentEntityFact === null || $entityFact === null ? null
                : $context.':'.$scope->value.':'.DatabaseRow::string($row, 'created_at').':'
                    .$currentEntityFact.':'.$entityFact;
        }
        if ($context !== 'unit') {
            return null;
        }
        $row = DB::table('user_business_associations as association')
            ->join('business_entities as unit', 'unit.id', '=', 'association.unit_id')
            ->join('business_entities as parent', 'parent.id', '=', 'unit.parent_organization_id')
            ->join('customer_account_bindings as customer_binding', function ($join): void {
                $join->on('customer_binding.user_id', '=', 'association.user_id')
                    ->on('customer_binding.organization_id', '=', 'unit.parent_organization_id');
            })
            ->where('association.user_id', $account->value)->where('association.unit_id', $scope->value)
            ->whereIn('unit.kind', ['distributor', 'shop'])->where('parent.kind', 'organization')
            ->first([
                'association.id as association_id', 'association.version as association_version',
                'association.created_at as association_created_at', 'association.ended_at', 'association.suspended_at',
                'unit.id as unit_id', 'unit.kind as unit_kind', 'unit.state as unit_state',
                'unit.version as unit_version', 'unit.lifecycle_operation_id as unit_operation_id',
                'unit.created_at as unit_created_at', 'parent.id as parent_id', 'parent.kind as parent_kind',
                'parent.state as parent_state', 'parent.version as parent_version',
                'parent.lifecycle_operation_id as parent_operation_id', 'parent.created_at as parent_created_at',
                'customer_binding.created_at as binding_created_at',
            ]);
        if ($row === null || CarbonImmutable::parse(DatabaseRow::string($row, 'association_created_at'))->greaterThan($at)
            || ! $this->bindingCreatedBy((object) ['created_at' => DatabaseRow::string($row, 'binding_created_at')], $at)) {
            return null;
        }
        if (DatabaseRow::nullableString($row, 'ended_at') !== null
            || DatabaseRow::nullableString($row, 'suspended_at') !== null) {
            return null;
        }
        if ($basis === 'current_authorized') {
            $associationState = 'active';
            $associationVersion = DatabaseRow::integer($row, 'association_version');
        } else {
            $associationHistory = DB::table('user_business_association_history')
                ->where('association_id', DatabaseRow::string($row, 'association_id'))
                ->where('recorded_at', '<=', $at)->orderByDesc('version')->first(['action', 'version']);
            $associationState = $associationHistory === null ? 'establish' : DatabaseRow::string($associationHistory, 'action');
            $associationVersion = $associationHistory === null ? 1 : DatabaseRow::integer($associationHistory, 'version');
            if (! in_array($associationState, ['establish', 'activate'], true)) {
                return null;
            }
        }
        $currentUnitFact = $this->businessEntityFact($row, 'current_authorized', CarbonImmutable::now('UTC'), 'unit');
        $currentParentFact = $this->businessEntityFact($row, 'current_authorized', CarbonImmutable::now('UTC'), 'parent');
        $unitFact = $basis === 'event'
            ? $this->businessEntityFact($row, 'event', $at, 'unit') : $currentUnitFact;
        $parentFact = $basis === 'event'
            ? $this->businessEntityFact($row, 'event', $at, 'parent') : $currentParentFact;

        return $currentUnitFact === null || $currentParentFact === null || $unitFact === null || $parentFact === null ? null
            : 'unit:'.DatabaseRow::string($row, 'association_id').':'.DatabaseRow::integer($row, 'association_version')
                .':'.$associationVersion.':'.$associationState.':'.$currentUnitFact.':'.$currentParentFact.':'.$unitFact.':'.$parentFact;
    }

    private function bindingCreatedBy(?object $row, CarbonImmutable $at): bool
    {
        return $row !== null && CarbonImmutable::parse(DatabaseRow::string($row, 'created_at'))->lessThanOrEqualTo($at);
    }

    private function businessEntityFact(
        object $row,
        string $basis,
        CarbonImmutable $at,
        string $prefix = 'entity',
    ): ?string {
        $createdAtColumn = $prefix === 'entity' ? 'entity_created_at' : $prefix.'_created_at';
        if (CarbonImmutable::parse(DatabaseRow::string($row, $createdAtColumn))->greaterThan($at)) {
            return null;
        }
        if ($basis === 'current_authorized') {
            $state = DatabaseRow::string($row, $prefix === 'entity' ? 'state' : $prefix.'_state');
            $version = DatabaseRow::integer($row, $prefix === 'entity' ? 'version' : $prefix.'_version');
            $operation = DatabaseRow::nullableString($row, $prefix === 'entity'
                ? 'lifecycle_operation_id' : $prefix.'_operation_id');
        } else {
            $entityIdColumn = $prefix === 'entity' ? 'id' : $prefix.'_id';
            $history = DB::table('business_lifecycle_history')
                ->where('business_id', DatabaseRow::string($row, $entityIdColumn))
                ->where('effective_at', '<=', $at)->orderByDesc('effective_at')->orderByDesc('version')
                ->first(['operation_id', 'next_state', 'version']);
            if ($history === null) {
                return null;
            }
            $state = DatabaseRow::string($history, 'next_state');
            $version = DatabaseRow::integer($history, 'version');
            $operation = DatabaseRow::string($history, 'operation_id');
        }
        if ($state !== 'Active' || $operation === null) {
            return null;
        }

        return $operation.':'.$version;
    }
}
