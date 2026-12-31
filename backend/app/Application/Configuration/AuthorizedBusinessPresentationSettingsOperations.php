<?php

declare(strict_types=1);

namespace App\Application\Configuration;

use App\Application\Authorization\CentralAuthorization;
use App\Application\Authorization\RoleOwner;
use App\Application\Execution\TrustedContext;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Authenticates the exact business target before applying a scoped presentation-setting write. */
final readonly class AuthorizedBusinessPresentationSettingsOperations
{
    public function __construct(
        private CentralAuthorization $authorization,
        private BusinessPresentationSettingsGateway $settings,
    ) {}

    public function set(
        TrustedContext $actor,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        RoleOwner $scope,
        string $key,
        mixed $value,
        int $expectedRevision,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): int {
        return DB::transaction(function () use (
            $actor, $session, $secret, $scope, $key, $value, $expectedRevision, $requestKey, $reason,
        ): int {
            SecurityChangeFence::acquire();
            $this->authorization->businessGrant(
                $actor, $session, $secret, 'configuration.update', $scope->id,
            );

            return $this->settings->set(
                $actor, $scope, $key, $value, $expectedRevision, $requestKey, $reason,
            );
        }, 3);
    }
}
