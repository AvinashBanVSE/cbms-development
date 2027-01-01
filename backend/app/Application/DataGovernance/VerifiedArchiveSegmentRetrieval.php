<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Domain\DataGovernance\ArchiveManifest;
use InvalidArgumentException;

/** Returns a segment only through current storage authorization and exact manifest binding. */
final readonly class VerifiedArchiveSegmentRetrieval
{
    public function __construct(private ArchiveSegmentContentReader $content) {}

    public function retrieve(
        ArchiveManifest $manifest,
        string $segmentId,
        ObjectStorageAccessRequest $access,
        string $reason,
    ): ObjectStorageRetrievedContent {
        if ($access->purpose !== 'archive_read' || ! $manifest->isVerified()) {
            throw new InvalidArgumentException('Verified archive retrieval is unavailable.');
        }
        $segment = $manifest->segment($segmentId);
        if ($access->reference->key() !== $segment->storageObjectReference->key()) {
            throw new InvalidArgumentException('Verified archive retrieval is unavailable.');
        }

        $content = $this->content->read($access, $reason);
        if ($content->reference->key() !== $segment->storageObjectReference->key()
            || $content->version !== $segment->storageObjectVersion
            || $content->contentLength !== $segment->contentLength
            || ! hash_equals($segment->sha256, $content->sha256)) {
            if (is_resource($content->stream)) {
                fclose($content->stream);
            }
            throw new InvalidArgumentException('Verified archive segment integrity mismatch.');
        }

        return $content;
    }
}
