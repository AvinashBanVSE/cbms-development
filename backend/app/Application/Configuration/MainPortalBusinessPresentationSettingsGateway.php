<?php

declare(strict_types=1);

namespace App\Application\Configuration;

use App\Application\Authorization\RoleOwner;
use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\TrustedContext;
use App\Application\Security\MainPortalInstallationAccess;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use SensitiveParameter;

/** Binds an installed Main Portal account to an explicitly targeted business setting write. */
class MainPortalBusinessPresentationSettingsGateway
{
    public function __construct(
        private readonly MainPortalInstallationAccess $installation,
        private readonly AuthorizedBusinessPresentationSettingsOperations $operations,
    ) {}

    public function set(
        CanonicalIdentifier $portalTarget,
        CanonicalIngress $ingress,
        CanonicalIdentifier $account,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        string $scopeKind,
        CanonicalIdentifier $scopeId,
        string $key,
        mixed $value,
        int $expectedRevision,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): int {
        if (! in_array($scopeKind, ['provider', 'organization', 'distributor', 'shop'], true)) {
            throw new InvalidArgumentException('Business presentation setting scope is unavailable.');
        }
        $portal = CanonicalIdentifier::fromString($this->installation->resolve($portalTarget, $ingress, $account));
        $actor = TrustedContext::fromVerifiedFacts($account, $account, 'main', $portal, 'configuration');

        return $this->operations->set(
            $actor,
            $session,
            $secret,
            new RoleOwner($scopeKind, $scopeId),
            $key,
            $value,
            $expectedRevision,
            $requestKey,
            $reason,
        );
    }
}
