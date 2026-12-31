<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

/** Validates untrusted CSV bytes into an immutable, provenance-bound, non-authoritative batch.
 *
 * @see Documentation/Normative/Master/CBM_MASTER_BUSINESS_AND_ARCHITECTURE_DECISIONS..md §6B.2
 * @see Documentation/Normative/Master/CBM_MASTER_BUSINESS_AND_ARCHITECTURE_DECISIONS..md §6B.3(D)-(E)
 * @see Documentation/Normative/Master/CBM_MASTER_BUSINESS_AND_ARCHITECTURE_DECISIONS..md §6B.7
 */
final class IndianReferenceDataImporter
{
    public function importCsv(
        string $dataset,
        int $version,
        string $sourceReference,
        string $contents,
    ): ReferenceDataImportBatch {
        return ReferenceDataImportBatch::fromCsv($dataset, $version, $sourceReference, $contents);
    }
}
