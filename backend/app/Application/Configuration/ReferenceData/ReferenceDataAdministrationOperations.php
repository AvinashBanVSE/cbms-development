<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Authorization\CentralAuthorization;
use App\Application\Execution\TrustedContext;
use App\Shared\Identity\CanonicalIdentifier;
use SensitiveParameter;

/** Composes authenticated Main Portal reference-data staging and activation workflows. */
final readonly class ReferenceDataAdministrationOperations
{
    public function __construct(
        private CentralAuthorization $authorization,
        private AuthorityChangeGuard $safeguards,
    ) {}

    public function stageCsv(
        TrustedContext $actor,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        string $dataset,
        int $version,
        string $sourceReference,
        string $contents,
        string $reason,
    ): string {
        $guard = new AuthenticatedReferenceDataChange(
            $this->authorization, $actor, $session, $secret, $this->safeguards,
        );

        return (new ReferenceDataImportStagingService(
            new IndianReferenceDataImporter,
            new DatabaseReferenceDataImportStore($guard),
        ))->stageCsv($dataset, $version, $sourceReference, $contents, $actor->account, $reason);
    }

    public function activate(
        TrustedContext $actor,
        CanonicalIdentifier $session,
        #[SensitiveParameter] string $secret,
        CanonicalIdentifier $batch,
        CanonicalIdentifier $requestKey,
        string $reason,
    ): ReferenceDataActiveSnapshot {
        $guard = new AuthenticatedReferenceDataChange(
            $this->authorization, $actor, $session, $secret, $this->safeguards,
        );

        return (new DatabaseReferenceDataActivationStore($guard))->activate(
            $batch, $actor->account, $requestKey, $reason,
        );
    }
}
