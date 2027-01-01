<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageRetrievalCoordinator;
use App\Application\Storage\ObjectStorageRetrievedContent;

/** Reuses the common storage coordinator; no independent archive authorization. */
final readonly class ObjectStorageArchiveSegmentContentReader implements ArchiveSegmentContentReader
{
    public function __construct(private ObjectStorageRetrievalCoordinator $retrieval) {}

    public function read(ObjectStorageAccessRequest $request, string $reason): ObjectStorageRetrievedContent
    {
        return $this->retrieval->retrieveContent($request, $reason);
    }
}
