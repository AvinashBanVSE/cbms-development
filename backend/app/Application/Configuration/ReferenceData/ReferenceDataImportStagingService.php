<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

use App\Shared\Identity\CanonicalIdentifier;

/** Validates supplied source bytes and stages the resulting non-authoritative batch. */
final readonly class ReferenceDataImportStagingService
{
    public function __construct(
        private IndianReferenceDataImporter $importer,
        private ReferenceDataImportStore $store,
    ) {}

    /**
     * @param  string  $contents  Exact untrusted CSV source bytes represented as UTF-8.
     * @return string Stable staged batch identity.
     */
    public function stageCsv(
        string $dataset,
        int $version,
        string $sourceReference,
        string $contents,
        CanonicalIdentifier $actor,
        string $reason,
    ): string {
        $batch = $this->importer->importCsv($dataset, $version, $sourceReference, $contents);

        return $this->store->stage($batch, $actor, $reason);
    }
}
