<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Domain\DataGovernance\ArchiveManifest;
use InvalidArgumentException;
use Throwable;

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
            || $content->contentLength !== $segment->contentLength) {
            if (is_resource($content->stream)) {
                fclose($content->stream);
            }
            throw new InvalidArgumentException('Verified archive segment integrity mismatch.');
        }

        $verifiedStream = fopen('php://temp', 'w+b');
        if (! is_resource($verifiedStream)) {
            fclose($content->stream);
            throw new InvalidArgumentException('Verified archive segment integrity mismatch.');
        }

        $hash = hash_init('sha256');
        $length = 0;
        try {
            while (! feof($content->stream)) {
                $chunk = fread($content->stream, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($content->stream))) {
                    throw new InvalidArgumentException('Verified archive segment integrity mismatch.');
                }
                if ($chunk === '') {
                    break;
                }
                $chunkLength = strlen($chunk);
                if ($chunkLength > $segment->contentLength - $length
                    || fwrite($verifiedStream, $chunk) !== $chunkLength) {
                    throw new InvalidArgumentException('Verified archive segment integrity mismatch.');
                }
                $length += $chunkLength;
                hash_update($hash, $chunk);
            }
            $digest = hash_final($hash);
        } catch (Throwable $exception) {
            fclose($content->stream);
            fclose($verifiedStream);
            throw new InvalidArgumentException('Verified archive segment integrity mismatch.', 0, $exception);
        }

        fclose($content->stream);
        if ($length !== $segment->contentLength || ! hash_equals($segment->sha256, $digest)
            || ! hash_equals($segment->sha256, $content->sha256) || fseek($verifiedStream, 0) !== 0) {
            fclose($verifiedStream);
            throw new InvalidArgumentException('Verified archive segment integrity mismatch.');
        }

        return new ObjectStorageRetrievedContent(
            $verifiedStream,
            $content->reference,
            $content->version,
            $content->versionReference,
            $length,
            $digest,
        );
    }
}
