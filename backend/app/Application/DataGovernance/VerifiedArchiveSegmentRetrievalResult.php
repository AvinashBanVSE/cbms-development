<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageRetrievedContent;

/** Verified bytes paired with the exact operation, scope and audit evidence. */
final readonly class VerifiedArchiveSegmentRetrievalResult
{
    public function __construct(
        public ObjectStorageRetrievedContent $content,
        public ArchiveSegmentRetrievalEvidence $evidence,
    ) {}
}
