<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Application\Execution\CanonicalIngress;
use App\Shared\Identity\CanonicalIdentifier;
use SensitiveParameter;

interface MainPortalReferenceDataAdministrationGatewayContract
{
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
    ): string;

    public function activate(
        CanonicalIdentifier $target,
        CanonicalIngress $ingress,
        CanonicalIdentifier $account,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        CanonicalIdentifier $batch,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): ReferenceDataActiveSnapshot;
}
