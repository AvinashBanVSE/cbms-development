<?php

declare(strict_types=1);

namespace App\Application\Security;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Transaction-bound persistence for an already authorized Mobile activation operation. */
final class MobileActivationWriter
{
    public function activate(
        CanonicalIdentifier $userId,
        string $instanceKey,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
        DateTimeImmutable $effectiveAt,
    ): MobileActivationRecord {
        $this->requireTransaction();
        $this->requireInstance($instanceKey);
        $this->requireEvidence($actorReference, $reason);
        $user = SecurityAccounts::lock($userId);
        SecurityAccounts::binding($userId->value);
        if ($user->state !== 'Active') {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }

        /** @var object{user_activation_generation: int}|null $credential */
        $credential = DB::table('credential_identities')->where('user_id', $userId->value)->lockForUpdate()->first(['user_activation_generation']);
        if ($credential === null || $credential->user_activation_generation >= PHP_INT_MAX) {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }
        /** @var object{id: string, instance_key: string, generation: int}|null $current */
        $current = DB::table('user_mobile_activations')->where('user_id', $userId->value)->where('state', 'Active')
            ->lockForUpdate()->first(['id', 'instance_key', 'generation']);
        if ($current !== null && $current->instance_key === $instanceKey &&
            $current->generation === $credential->user_activation_generation) {
            return new MobileActivationRecord(CanonicalIdentifier::fromString($current->id), $userId,
                $current->instance_key, $current->generation);
        }

        $generation = $credential->user_activation_generation + 1;
        $changed = DB::table('credential_identities')->where('user_id', $userId->value)
            ->where('user_activation_generation', $credential->user_activation_generation)
            ->update(['user_activation_generation' => $generation]);
        if ($changed !== 1) {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }

        if ($current !== null) {
            $this->revokeCurrent($current->id, $operationId, $actorReference, 'Mobile instance replaced', $effectiveAt);
        }
        $this->revokeMobileSessions($userId->value, 'Mobile activation replaced', $effectiveAt);

        $id = CanonicalIdentifier::generate();
        DB::table('user_mobile_activations')->insert([
            'id' => $id->value,
            'user_id' => $userId->value,
            'instance_key' => $instanceKey,
            'generation' => $generation,
            'state' => 'Active',
            'action' => $current === null ? 'Activated' : 'Replaced',
            'event_id' => CanonicalIdentifier::generate()->value,
            'operation_id' => $operationId->value,
            'prior_activation_id' => $current?->id,
            'actor_reference' => $actorReference,
            'reason' => $reason,
            'effective_at' => $effectiveAt,
            'activated_at' => $effectiveAt,
            'revoked_at' => null,
            'created_at' => $effectiveAt,
            'updated_at' => $effectiveAt,
        ]);

        return new MobileActivationRecord($id, $userId, $instanceKey, $generation);
    }

    public function revoke(
        CanonicalIdentifier $userId,
        CanonicalIdentifier $activationId,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
        DateTimeImmutable $effectiveAt,
    ): void {
        $this->requireTransaction();
        $this->requireEvidence($actorReference, $reason);
        $user = SecurityAccounts::lock($userId);
        /** @var object{user_activation_generation: int}|null $credential */
        $credential = DB::table('credential_identities')->where('user_id', $userId->value)->lockForUpdate()->first(['user_activation_generation']);
        /** @var object{id: string, instance_key: string, generation: int}|null $current */
        $current = DB::table('user_mobile_activations')->where('id', $activationId->value)->where('user_id', $user->id)
            ->where('state', 'Active')->lockForUpdate()->first(['id', 'instance_key', 'generation']);
        if ($credential === null || $credential->user_activation_generation >= PHP_INT_MAX || $current === null ||
            $current->generation !== $credential->user_activation_generation) {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }
        $changed = DB::table('credential_identities')->where('user_id', $userId->value)
            ->where('user_activation_generation', $credential->user_activation_generation)
            ->update(['user_activation_generation' => $credential->user_activation_generation + 1]);
        if ($changed !== 1) {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }
        $this->revokeCurrent($current->id, $operationId, $actorReference, $reason, $effectiveAt);
        $this->revokeMobileSessions($userId->value, 'Mobile activation revoked', $effectiveAt);
    }

    private function revokeCurrent(
        string $id,
        CanonicalIdentifier $operationId,
        string $actorReference,
        string $reason,
        DateTimeImmutable $effectiveAt,
    ): void {
        $changed = DB::table('user_mobile_activations')->where('id', $id)->where('state', 'Active')->update([
            'state' => 'Revoked', 'action' => 'Revoked', 'event_id' => CanonicalIdentifier::generate()->value,
            'operation_id' => $operationId->value, 'prior_activation_id' => null,
            'actor_reference' => $actorReference, 'reason' => $reason, 'effective_at' => $effectiveAt,
            'revoked_at' => $effectiveAt, 'updated_at' => $effectiveAt,
        ]);
        if ($changed !== 1) {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }
    }

    private function revokeMobileSessions(string $userId, string $reason, DateTimeImmutable $at): void
    {
        $sessions = DB::table('normal_sessions')->where('client', 'mobile')->where('state', 'Active')
            ->whereIn('identity_id', DB::table('account_session_identities')->select('id')->where('user_id', $userId));
        (clone $sessions)->where(function (Builder $query) use ($at): void {
            $query->where('idle_deadline', '<=', $at)->orWhere('absolute_deadline', '<=', $at);
        })->update(['state' => 'Expired', 'end_reason' => 'Effective deadline', 'ended_at' => $at]);
        $sessions->update(['state' => 'Revoked', 'end_reason' => $reason, 'ended_at' => $at]);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Mobile activation persistence requires its owning operation transaction.');
        }
    }

    private function requireInstance(string $instanceKey): void
    {
        if ($instanceKey === '' || $instanceKey !== trim($instanceKey) || strlen($instanceKey) > 150 ||
            preg_match('//u', $instanceKey) !== 1 || preg_match('/[[:cntrl:]]/', $instanceKey) === 1) {
            throw new InvalidArgumentException('Mobile activation evidence is unavailable.');
        }
    }

    private function requireEvidence(string $actorReference, string $reason): void
    {
        if ($actorReference === '' || $actorReference !== trim($actorReference) || strlen($actorReference) > 150 ||
            preg_match('//u', $actorReference) !== 1 || preg_match('/[[:cntrl:]]/', $actorReference) === 1 ||
            $reason === '' || $reason !== trim($reason) || strlen($reason) > 500 ||
            preg_match('//u', $reason) !== 1 || preg_match('/[[:cntrl:]]/', $reason) === 1) {
            throw new InvalidArgumentException('Mobile activation evidence is unavailable.');
        }
    }
}
