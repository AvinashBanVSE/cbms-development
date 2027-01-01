<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Shared\Identity\CanonicalIdentifier;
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
        CanonicalIdentifier $retrievalOperationId,
        ArchiveSegmentRetrievalEvidence $evidence,
    ): VerifiedArchiveSegmentRetrievalResult {
        if ($access->purpose !== 'archive_read' || ! $manifest->isVerified()) {
            throw new InvalidArgumentException('Verified archive retrieval is unavailable.');
        }
        $segment = $manifest->segment($segmentId);
        if ($access->reference->key() !== $segment->storageObjectReference->key()) {
            throw new InvalidArgumentException('Verified archive retrieval is unavailable.');
        }
        if (! $evidence->appliesTo($retrievalOperationId, $manifest, $segment, $access)) {
            throw new InvalidArgumentException('Verified archive retrieval evidence is unavailable.');
        }

        $content = $this->content->read($access, $reason);
        try {
            $verifiedContent = ArchiveStoredContentVerifier::verify(
                $content,
                $segment->storageObjectReference,
                $segment->storageObjectVersion,
                $segment->contentLength,
                $segment->sha256,
            );

            return new VerifiedArchiveSegmentRetrievalResult($verifiedContent, $evidence);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Verified archive segment integrity mismatch.', 0, $exception);
        }
    }
}
