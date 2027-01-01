<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Application\Execution\CanonicalIngress;
use App\Application\Execution\TrustedContext;
use App\Application\Security\MainPortalInstallationAccess;
use App\Shared\Identity\CanonicalIdentifier;
use SensitiveParameter;

/** Binds reference-data administration to an installed Main Portal account. */
final readonly class MainPortalReferenceDataAdministrationGateway implements MainPortalReferenceDataAdministrationGatewayContract
{
    public function __construct(
        private MainPortalInstallationAccess $installation,
        private ReferenceDataAdministrationOperations $operations,
    ) {}

    public function stageCsv(
        CanonicalIdentifier $target,
        CanonicalIngress $ingress,
        CanonicalIdentifier $account,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        string $dataset,
        int $version,
        string $sourceReference,
        string $contents,
        string $reason,
    ): string {
        $portal = CanonicalIdentifier::fromString($this->installation->resolve($target, $ingress, $account));
        $actor = TrustedContext::fromVerifiedFacts($account, $account, 'main', $portal, 'configuration');

        return $this->operations->stageCsv(
            $actor, $session, $secret, $dataset, $version, $sourceReference, $contents, $reason,
        );
    }

    public function activate(
        CanonicalIdentifier $target,
        CanonicalIngress $ingress,
        CanonicalIdentifier $account,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        CanonicalIdentifier $batch,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): ReferenceDataActiveSnapshot {
        $portal = CanonicalIdentifier::fromString($this->installation->resolve($target, $ingress, $account));
        $actor = TrustedContext::fromVerifiedFacts($account, $account, 'main', $portal, 'configuration');

        return $this->operations->activate($actor, $session, $secret, $batch, $requestKey, $reason);
    }
}
