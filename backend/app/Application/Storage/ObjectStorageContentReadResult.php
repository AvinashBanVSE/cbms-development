<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/** Provider result for a single version-bound content read. */
final readonly class ObjectStorageContentReadResult
{
    /** @param resource|null $stream */
    public function __construct(
        public ObjectStorageOperationResult $operation,
        public mixed $stream,
    ) {
        if ($stream !== null && ! is_resource($stream)) {
            throw new InvalidArgumentException('Object storage content stream is unavailable.');
        }
        if ($operation->state === ObjectStorageOperationState::Committed && ! is_resource($stream)) {
            throw new InvalidArgumentException('Committed object storage content is unavailable.');
        }
    }
}
