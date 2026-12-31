<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/** Integrity-checked content stream; the caller owns and must close the stream. */
final readonly class ObjectStorageRetrievedContent
{
    /** @param resource $stream */
    public function __construct(
        public mixed $stream,
        public ObjectStorageReference $reference,
        public int $version,
        public string $versionReference,
        public int $contentLength,
        public string $sha256,
    ) {
        if (! is_resource($stream) || $version < 1 || $contentLength < 0
            || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
            throw new InvalidArgumentException('Retrieved object storage content is unavailable.');
        }
    }
}
