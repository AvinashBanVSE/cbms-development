<?php

declare(strict_types=1);

namespace App\Application\Provisioning;

use App\Application\Authorization\CentralAuthorization;
use App\Application\Commercial\CommercialInitialProvisioning;
use App\Application\Execution\TrustedContext;
use App\Domain\BusinessIdentity\BusinessKind;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Database-backed prerequisite participant for the implemented initial Trial creation path. */
final readonly class DatabaseCreationPrerequisites implements CreationPrerequisites
{
    public function __construct(
        private CentralAuthorization $authorization,
        private CommercialInitialProvisioning $commercial,
    ) {}

    public function assertCurrentCreator(TrustedContext $actor, CreationPlan $plan): void
    {
        if ($actor->purpose !== 'provisioning' || $actor->actor->value !== $actor->account->value
            || ! $plan->permitsCreator($actor->kind, $actor->context)) {
            throw new InvalidArgumentException('Current creation authority is unavailable.');
        }

        // AuthenticatedCreation performs the session and factor check. This re-evaluates
        // the exact current candidate authority inside the same transaction.
        $this->authorization->creationCandidate($actor->account, $actor->context, $plan, false);
    }

    public function assertCommercialBeforeAccount(TrustedContext $actor, CreationPlan $plan,
        CanonicalIdentifier $business, string $attempt): CreationCapacity
    {
        if ($business->value !== $plan->business->value || $plan->profile === null) {
            throw new InvalidArgumentException('Initial commercial creation is unavailable.');
        }
        $this->assertCurrentCreator($actor, $plan);
        $this->assertPendingAttempt($actor, $plan, $attempt);

        if ($plan->kind->isUnit()) {
            return $this->commercial->reserveExistingBusinessUnitCapacity($actor, $plan, $attempt,
                'reserve combined Organization Business Unit capacity before account establishment');
        }
        if ($plan->accountBinding === null || $plan->commercialAcceptance === null
            || ! in_array($plan->kind, [BusinessKind::Provider, BusinessKind::Organization], true)) {
            throw new InvalidArgumentException('Initial commercial creation is unavailable.');
        }

        if ($plan->selectedRegularCommercialOffer !== null) {
            return $this->commercial->establish($actor, $plan, $attempt,
                $plan->selectedRegularCommercialOffer, [],
                'establish accepted regular commercial offer before first account');
        }

        return $this->commercial->establishConfiguredTrial($actor, $plan, $attempt,
            'establish configured initial commercial Trial before first account');
    }

    public function assertCompleteAuthorityAndCapacity(TrustedContext $actor, CreationPlan $plan,
        CanonicalIdentifier $business, CanonicalIdentifier $account, string $attempt,
        ?CreationCapacity $capacity = null): void
    {
        if ($business->value !== $plan->business->value || $plan->profile === null) {
            throw new InvalidArgumentException('Initial authority and capacity are unavailable.');
        }
        $this->assertCurrentCreator($actor, $plan);
        $this->assertPendingAttempt($actor, $plan, $attempt);

        $membership = DB::table('authorization_role_assignments as memberships')
            ->join('authorization_roles as roles', 'roles.id', '=', 'memberships.role_id')
            ->join('authorization_role_versions as definitions', function (JoinClause $join): void {
                $join->on('definitions.role_id', '=', 'roles.id')->on('definitions.version', '=', 'roles.version');
            })
            ->join('authorization_initial_profiles as profiles', function (JoinClause $join): void {
                $join->on('profiles.template_id', '=', 'definitions.template_id');
            })
            ->where('memberships.initial_attempt_id', $attempt)
            ->where('memberships.account_id', $account->value)
            ->whereNull('memberships.ended_at')
            ->where('roles.owner_kind', $plan->kind->value)
            ->where('roles.owner_id', $business->value)
            ->where('roles.state', 'Active')->where('roles.version', 1)
            ->where('definitions.version', 1)
            ->where('definitions.template_id', $plan->profile->id->value)
            ->where('definitions.template_version', $plan->profile->version)
            ->where('profiles.entity_kind', $plan->kind->value)
            ->sharedLock()->first(['memberships.id', 'definitions.permission_ids']);
        if ($membership === null || ! is_string($membership->id)) {
            throw new InvalidArgumentException('Exact initial Role and assignment are unavailable.');
        }

        $selector = $plan->kind === BusinessKind::Organization ? 'Dynamic' : 'Self';
        $scope = DB::table('authorization_scope_mappings')->where('account_id', $account->value)
            ->where('context_id', $business->value)->where('target_id', $business->value)
            ->where('selector', $selector)->whereNull('ended_at')->where('excluded', false)
            ->when($selector === 'Dynamic', fn ($query) => $query->where('initial_assignment_id', $membership->id),
                fn ($query) => $query->whereNull('initial_assignment_id'))
            ->sharedLock()->first(['id']);
        if ($scope === null) {
            throw new InvalidArgumentException('Exact initial authority scope is unavailable.');
        }

        $expected = $this->permissionIds($membership->permission_ids);
        $parentManaged = $plan->kind->isUnit() && ! $plan->localManagement;
        $granted = [];
        if (! $parentManaged) {
            foreach (DB::table('authorization_direct_grants')->where('account_id', $account->value)
                ->where('context_id', $business->value)->where('capability', 'manage')->whereNull('ended_at')
                ->sharedLock()->orderBy('permission_id')->pluck('permission_id') as $permission) {
                if (! is_string($permission)) {
                    throw new InvalidArgumentException('Exact initial management grants are unavailable.');
                }
                $granted[] = $permission;
            }
        }
        sort($granted);
        if ($granted !== ($parentManaged ? [] : $expected)) {
            throw new InvalidArgumentException('Exact initial management grants are unavailable.');
        }

        $reservation = DB::table('capacity_allocations')->where('attempt_id', $attempt)->where('state', 'reserved')
            ->whereRaw('expires_at > clock_timestamp()')->sharedLock()->first(['id']);
        if ($reservation === null) {
            throw new InvalidArgumentException('Initial commercial capacity reservation is unavailable.');
        }
        if (in_array($plan->kind, [BusinessKind::Provider, BusinessKind::Organization], true)) {
            $this->commercial->assertEstablished($actor, $plan, $business, $attempt, $capacity);
        }
    }

    private function assertPendingAttempt(TrustedContext $actor, CreationPlan $plan, string $attempt): void
    {
        if (DB::transactionLevel() < 1 || DB::table('execution_attempts')->where('id', $attempt)
            ->where('owner', 'business-identity')->where('operation', $plan->operation())
            ->where('context_key', $actor->context->value)->where('request_binding', $plan->binding($actor))
            ->where('status', 'pending')->sharedLock()->first(['id']) === null) {
            throw new InvalidArgumentException('Exact pending creation attempt is unavailable.');
        }
    }

    /** @return list<string> */
    private function permissionIds(mixed $value): array
    {
        if (is_string($value)) {
            try {
                $value = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new InvalidArgumentException('Initial Role permissions are unavailable.', previous: $exception);
            }
        }
        if (! is_array($value) || ! array_is_list($value)) {
            throw new InvalidArgumentException('Initial Role permissions are unavailable.');
        }
        $permissions = [];
        foreach ($value as $permission) {
            if (! is_string($permission) || $permission === '') {
                throw new InvalidArgumentException('Initial Role permissions are unavailable.');
            }
            $permissions[] = $permission;
        }
        if (count($permissions) !== count(array_unique($permissions))) {
            throw new InvalidArgumentException('Initial Role permissions are unavailable.');
        }
        sort($permissions);

        return $permissions;
    }
}
