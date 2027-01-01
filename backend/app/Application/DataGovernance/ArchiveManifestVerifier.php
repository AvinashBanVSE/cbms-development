<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestSegment;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Verifies source evidence and reads every exact segment through current storage authority.
 * Group 13: 13.07.R11-R15, R26 and 13.08.R07.
 */
final readonly class ArchiveManifestVerifier
{
    public function __construct(private ArchiveSegmentContentReader $content) {}

    /** @param list<mixed> $requests */
    public function verify(
        ArchiveManifest $manifest,
        array $requests,
        ArchiveManifestVerificationEvidence $evidence,
        CanonicalIdentifier $verificationId,
        DateTimeImmutable $verifiedAt,
    ): ArchiveManifest {
        if (! $evidence->passesFor($manifest, $verificationId)
            || $verifiedAt < $manifest->generatedAt
            || count($requests) !== count($manifest->segments)) {
            throw new InvalidArgumentException('Archive manifest verification is incomplete.');
        }

        $requestBySegment = [];
        foreach ($requests as $request) {
            if (! $request instanceof ArchiveSegmentVerificationRequest
                || isset($requestBySegment[$request->segmentId])) {
                throw new InvalidArgumentException('Archive manifest verification requests are unavailable.');
            }
            $requestBySegment[$request->segmentId] = $request;
        }

        foreach ($manifest->segments as $segment) {
            if (! $segment instanceof ArchiveManifestSegment
                || ! isset($requestBySegment[$segment->segmentId])) {
                throw new InvalidArgumentException('Archive manifest verification requests are unavailable.');
            }
            $request = $requestBySegment[$segment->segmentId];
            if ($request->access->purpose !== 'archive_verify'
                || $request->access->reference->key() !== $segment->storageObjectReference->key()) {
                throw new InvalidArgumentException('Archive manifest verification requests are unavailable.');
            }
        }

        foreach ($manifest->segments as $segment) {
            $request = $requestBySegment[$segment->segmentId];
            $content = $this->content->read($request->access, 'archive manifest verification');
            if (! $this->matchesSegmentBytes($content, $segment)) {
                throw new InvalidArgumentException('Archive manifest object verification failed.');
            }
        }

        return $manifest->withVerification(new ArchiveManifestVerification(
            $verificationId,
            $manifest->fingerprint(),
            $verifiedAt,
            $evidence->sourceInventoryComplete === true,
            true,
            $evidence->encryptionAndKeyRecoverable === true,
            $evidence->schemaCompatible === true,
            $evidence->dependenciesResolved === true,
            true,
        ));
    }

    private function matchesSegmentBytes(ObjectStorageRetrievedContent $content, ArchiveManifestSegment $segment): bool
    {
        try {
            if ($content->reference->key() !== $segment->storageObjectReference->key()
                || $content->version !== $segment->storageObjectVersion
                || $content->contentLength !== $segment->contentLength) {
                return false;
            }

            $hash = hash_init('sha256');
            $length = 0;
            while (! feof($content->stream)) {
                $chunk = fread($content->stream, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($content->stream))) {
                    return false;
                }
                if ($chunk === '') {
                    break;
                }
                $chunkLength = strlen($chunk);
                if ($chunkLength > $segment->contentLength - $length) {
                    return false;
                }
                $length += $chunkLength;
                hash_update($hash, $chunk);
            }

            $digest = hash_final($hash);

            return $length === $segment->contentLength
                && hash_equals($segment->sha256, $digest)
                && hash_equals($segment->sha256, $content->sha256);
        } catch (Throwable) {
            return false;
        } finally {
            if (is_resource($content->stream)) {
                fclose($content->stream);
            }
        }
    }
}
