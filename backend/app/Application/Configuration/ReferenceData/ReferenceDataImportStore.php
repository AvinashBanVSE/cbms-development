<?php

declare(strict_types=1);

namespace App\Application\Configuration\ReferenceData;

interface ReferenceDataImportStore
{
    /** Persist an immutable, non-authoritative staged batch and return its stable identity. */
    public function stage(ReferenceDataImportBatch $batch): string;
}
