<?php

declare(strict_types=1);

namespace App\Application\Configuration;

use App\Application\Authorization\CentralAuthorization;
use App\Application\Authorization\ProtectedRoleIdentity;
use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\TrustedContext;
use App\Application\Security\MainPortalInstallationAccess;
use App\Shared\Identity\CanonicalIdentifier;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use SensitiveParameter;

/** Current source-linked configuration inventory for the authenticated protected Main Portal Owner. */
class MainPortalConfigurationOverviewGateway
{
    public function __construct(
        private readonly MainPortalInstallationAccess $installation,
        private readonly CentralAuthorization $authorization,
        private readonly ConfigurationInitialization $configuration,
    ) {}

    /** @return array{portal:string, owner:string, settings:list<array<string,mixed>>, operations:list<array<string,mixed>>} */
    public function read(
        CanonicalIdentifier $target,
        CanonicalIngress $ingress,
        CanonicalIdentifier $account,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
    ): array {
        return DB::transaction(function () use ($target, $ingress, $account, $session, $secret): array {
            $portal = CanonicalIdentifier::fromString($this->installation->resolve($target, $ingress, $account));
            $actor = TrustedContext::fromVerifiedFacts($account, $account, 'main', $portal, 'configuration');
            $this->authorization->assertAuthenticated($actor, $session, $secret);
            if (ProtectedRoleIdentity::current($portal, $account) === null) {
                throw new InvalidArgumentException('Protected Main Portal Owner authority is unavailable.');
            }

            return [
                'portal' => $portal->value,
                'owner' => $account->value,
                'settings' => $this->configuration->settings($portal),
                'operations' => $this->configuration->operations('main'),
            ];
        }, 3);
    }
}
