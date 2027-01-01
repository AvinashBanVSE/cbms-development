<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageRetrievedContent;

/** Existing authorized storage boundary for scoped archive segment reads. */
interface ArchiveSegmentContentReader
{
    public function read(ObjectStorageAccessRequest $request, string $reason): ObjectStorageRetrievedContent;
}
