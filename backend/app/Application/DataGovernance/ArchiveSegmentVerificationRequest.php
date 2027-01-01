<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use InvalidArgumentException;

/** Current authorized read intent for one exact manifest segment. */
final readonly class ArchiveSegmentVerificationRequest
{
    public function __construct(
        public string $segmentId,
        public ObjectStorageAccessRequest $access,
    ) {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $segmentId) !== 1) {
            throw new InvalidArgumentException('Archive segment verification request unavailable.');
        }
    }
}
