<?php

declare(strict_types=1);

namespace App\Application\Security;

use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Shared account lock and exact current binding for credential and session changes.
 *
 * @phpstan-type SecurityAccount object{id: string, user_code: string, state: string, version: int, email: string, email_verified: bool, email_login_enabled: bool, username: ?string, username_login_enabled: bool, mobile: ?string, mobile_verified: bool, mobile_login_enabled: bool}
 */
final class SecurityAccounts
{
    /**
     * @return SecurityAccount
     */
    public static function lock(CanonicalIdentifier $account): object
    {
        SecurityChangeFence::acquire();
        /** @var SecurityAccount|null $user */
        $user = DB::table('user_masters')->where('id', $account->value)->lockForUpdate()->first();
        if ($user === null) {
            throw new InvalidArgumentException('Security operation rejected.');
        }

        return $user;
    }

    /** Acquire the shared fence before locking multiple account rows in canonical order. */
    public static function lockMany(CanonicalIdentifier $first, CanonicalIdentifier ...$accounts): void
    {
        SecurityChangeFence::acquire();
        $ids = array_values(array_unique(array_map(
            static fn (CanonicalIdentifier $account): string => $account->value,
            [$first, ...$accounts],
        )));
        sort($ids, SORT_STRING);
        DB::table('user_masters')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /** @param SecurityAccount $user */
    public static function matchesIdentifier(object $user, string $kind, string $value): bool
    {
        return match ($kind) {
            'email' => $user->email_verified && $user->email_login_enabled && strcasecmp($user->email, $value) === 0,
            'username' => $user->username_login_enabled && $user->username !== null && strcasecmp($user->username, $value) === 0,
            'mobile' => $user->mobile_verified && $user->mobile_login_enabled && $user->mobile === $value,
            default => false,
        };
    }

    /** @param SecurityAccount $user */
    public static function recoveryDestination(object $user, RecoveryChannel $channel): ?string
    {
        return match ($channel) {
            RecoveryChannel::Email => $user->email_verified ? $user->email : null,
            RecoveryChannel::Sms, RecoveryChannel::WhatsApp => $user->mobile_verified ? $user->mobile : null,
        };
    }

    /** @return array{kind: string, business: string} */
    public static function binding(string $user): array
    {
        $bindings = [];
        foreach (['main' => ['main_account_bindings', 'portal_id'], 'provider' => ['provider_account_bindings', 'provider_id'], 'customer' => ['customer_account_bindings', 'organization_id']] as $kind => [$table, $column]) {
            $value = DB::table($table)->where('user_id', $user)->value($column);
            if (is_string($value)) {
                $bindings[] = ['kind' => $kind, 'business' => $value];
            }
        }
        if (count($bindings) !== 1) {
            throw new InvalidArgumentException('Security operation rejected.');
        }

        return $bindings[0];
    }

    public static function isProtected(string $account): bool
    {
        return DB::table('protected_root_identity')->where('account_id', $account)->exists();
    }

    /** Called under the shared account lock, independently of Tenant Desktop Activation. */
    public static function fenceUserActivations(string $account, CanonicalIdentifier $operationId): void
    {
        /** @var object{user_activation_generation: int}|null $credential */
        $credential = DB::table('credential_identities')->where('user_id', $account)->lockForUpdate()->first(['user_activation_generation']);
        if ($credential === null || $credential->user_activation_generation >= PHP_INT_MAX) {
            throw new InvalidArgumentException('Security operation rejected.');
        }
        $changed = DB::table('credential_identities')->where('user_id', $account)
            ->where('user_activation_generation', $credential->user_activation_generation)
            ->update(['user_activation_generation' => $credential->user_activation_generation + 1]);
        if ($changed !== 1) {
            throw new InvalidArgumentException('Security operation rejected.');
        }
        /** @var object{id: string}|null $activation */
        $activation = DB::table('user_mobile_activations')->where('user_id', $account)->where('state', 'Active')
            ->lockForUpdate()->first(['id']);
        if ($activation !== null) {
            $at = now();
            $changed = DB::table('user_mobile_activations')->where('id', $activation->id)->where('state', 'Active')->update([
                'state' => 'Revoked', 'action' => 'Revoked', 'event_id' => CanonicalIdentifier::generate()->value,
                'operation_id' => $operationId->value, 'prior_activation_id' => null,
                'actor_reference' => 'system:security-recovery',
                'reason' => 'User-bound Mobile activation fenced by credential recovery',
                'effective_at' => $at, 'revoked_at' => $at, 'updated_at' => $at,
            ]);
            if ($changed !== 1) {
                throw new InvalidArgumentException('Security operation rejected.');
            }
        }
    }

    public static function activationCurrent(string $account, SessionBinding $binding): bool
    {
        if ($binding->client !== 'mobile') {
            return true;
        }
        $generation = DB::table('credential_identities')->where('user_id', $account)->value('user_activation_generation');
        $activation = DB::table('user_mobile_activations')->where('user_id', $account)->where('state', 'Active')
            ->where('instance_key', $binding->instance)->where('generation', $binding->instanceGeneration)->value('generation');

        return is_numeric($generation) && is_numeric($activation) && (int) $generation === $binding->userActivationGeneration
            && (int) $activation === $binding->instanceGeneration;
    }

    /** Serialize this with admission and keep the earliest effective terminal outcome. */
    public static function revokeSessions(string $account, string $reason): void
    {
        $sessions = DB::table('normal_sessions')->whereIn('identity_id', DB::table('account_session_identities')
            ->select('id')->where('user_id', $account))->where('state', 'Active');
        $at = now();
        (clone $sessions)->where(function (Builder $query) use ($at): void {
            $query->where('idle_deadline', '<=', $at)->orWhere('absolute_deadline', '<=', $at);
        })->update(['state' => 'Expired', 'end_reason' => 'Effective deadline', 'ended_at' => $at]);
        $sessions->update(['state' => 'Revoked', 'end_reason' => $reason, 'ended_at' => $at]);
    }
}
