<?php

declare(strict_types=1);

namespace App\Application\Security;

use App\Application\Authorization\CentralAuthorization;
use App\Application\Execution\TrustedContext;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/** Permission and exact Scope boundary for an authenticated User's Mobile activation operations. */
final readonly class AuthorizedMobileActivationOperations
{
    public function __construct(
        private CentralAuthorization $authorization,
        private MobileActivationWriter $writer = new MobileActivationWriter,
    ) {}

    public function activate(
        TrustedContext $actor,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        string $instanceKey,
        CanonicalIdentifier $operationId,
        string $reason,
        DateTimeImmutable $effectiveAt,
    ): MobileActivationRecord {
        if ($actor->account->value !== $actor->actor->value) {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }

        return DB::transaction(function () use ($actor, $session, $secret, $instanceKey, $operationId, $reason, $effectiveAt): MobileActivationRecord {
            SecurityChangeFence::acquire();
            SecurityAccounts::lock($actor->account);
            $credential = DB::table('credential_identities')->where('user_id', $actor->account->value)
                ->lockForUpdate()->first(['user_activation_generation']);
            $active = DB::table('user_mobile_activations')->where('user_id', $actor->account->value)
                ->where('state', 'Active')->lockForUpdate()->first(['instance_key', 'generation']);
            $operation = $active !== null && ($active->instance_key !== $instanceKey
                || $active->generation !== $credential?->user_activation_generation)
                ? 'devices.replace'
                : 'devices.activate';
            $this->authorization->businessGrant($actor, $session, $secret, $operation, $actor->context);

            return $this->writer->activate($actor->account, $instanceKey, $operationId,
                $actor->actor->value, $reason, $effectiveAt);
        }, 3);
    }

    /** @return list<MobileActivationRecord> */
    public function listCurrent(
        TrustedContext $actor,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
    ): array {
        if ($actor->account->value !== $actor->actor->value) {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }

        return DB::transaction(function () use ($actor, $session, $secret): array {
            $this->authorization->businessGrant($actor, $session, $secret, 'devices.view', $actor->context);
            /** @var object{id: string, user_id: string, instance_key: string, generation: int}|null $activation */
            $activation = DB::table('user_mobile_activations')->where('user_id', $actor->account->value)
                ->where('state', 'Active')->orderByDesc('activated_at')->first(['id', 'user_id', 'instance_key', 'generation']);
            if ($activation === null || ! SecurityAccounts::activationCurrent($actor->account->value,
                new SessionBinding('mobile', $activation->instance_key, $activation->generation, null, $activation->generation))) {
                return [];
            }

            return [new MobileActivationRecord(CanonicalIdentifier::fromString($activation->id),
                CanonicalIdentifier::fromString($activation->user_id), $activation->instance_key, $activation->generation)];
        }, 3);
    }

    public function revoke(
        TrustedContext $actor,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        CanonicalIdentifier $activationId,
        CanonicalIdentifier $operationId,
        string $reason,
        DateTimeImmutable $effectiveAt,
    ): void {
        if ($actor->account->value !== $actor->actor->value) {
            throw new InvalidArgumentException('Mobile activation is unavailable.');
        }

        DB::transaction(function () use ($actor, $session, $secret, $activationId, $operationId, $reason, $effectiveAt): void {
            SecurityChangeFence::acquire();
            SecurityAccounts::lock($actor->account);
            $this->authorization->businessGrant($actor, $session, $secret, 'devices.revoke', $actor->context);
            $this->writer->revoke($actor->account, $activationId, $operationId,
                $actor->actor->value, $reason, $effectiveAt);
        }, 3);
    }
}
