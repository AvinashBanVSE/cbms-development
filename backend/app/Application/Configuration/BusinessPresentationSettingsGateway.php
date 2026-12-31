<?php

declare(strict_types=1);

namespace App\Application\Configuration;

use App\Application\Authorization\RoleOwner;
use App\Application\Execution\TrustedContext;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Binds authenticated provider/customer context to its permitted presentation-setting scope. */
final readonly class BusinessPresentationSettingsGateway
{
    public function __construct(private BusinessPresentationSettings $settings) {}

    public function set(
        TrustedContext $actor,
        RoleOwner $scope,
        string $key,
        mixed $value,
        int $expectedRevision,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): int {
        if ($actor->purpose !== 'configuration') {
            throw new InvalidArgumentException('Business presentation setting context is unavailable.');
        }

        return DB::transaction(function () use (
            $actor, $scope, $key, $value, $expectedRevision, $requestKey, $reason,
        ): int {
            SecurityChangeFence::acquire();
            $this->assertScope($actor, $scope);

            return $this->settings->set(
                $scope, $key, $value, $expectedRevision, $actor->actor, $requestKey, $reason,
            );
        }, 3);
    }

    private function assertScope(TrustedContext $actor, RoleOwner $scope): void
    {
        if ($actor->kind === 'main') {
            $installed = DB::table('main_portal_identity as portal')
                ->join('installation_controls as control', 'control.target_id', '=', 'portal.target_id')
                ->where('portal.id', $actor->context->value)->where('control.state', 'installed')
                ->sharedLock()->exists();
            if (! $installed || ! in_array($scope->type, ['provider', 'organization', 'distributor', 'shop'], true)) {
                throw new InvalidArgumentException('Business presentation setting scope is unavailable.');
            }

            return;
        }

        if ($actor->kind === 'provider') {
            if ($scope->type !== 'provider' || $scope->id->value !== $actor->context->value) {
                throw new InvalidArgumentException('Business presentation setting scope is unavailable.');
            }

            return;
        }

        if ($actor->kind === 'organization') {
            if ($scope->type === 'organization' && $scope->id->value === $actor->context->value) {
                return;
            }
            if (in_array($scope->type, ['distributor', 'shop'], true)
                && DB::table('business_entities')->where('id', $scope->id->value)
                    ->where('kind', $scope->type)->where('state', 'Active')
                    ->where('parent_organization_id', $actor->context->value)->sharedLock()->exists()) {
                return;
            }

            throw new InvalidArgumentException('Business presentation setting scope is unavailable.');
        }

        if ($actor->kind === 'unit' && in_array($scope->type, ['distributor', 'shop'], true)
            && $scope->id->value === $actor->context->value) {
            return;
        }

        throw new InvalidArgumentException('Business presentation setting scope is unavailable.');
    }
}
