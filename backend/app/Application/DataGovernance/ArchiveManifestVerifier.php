<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ArchiveManifest;
use App\Domain\DataGovernance\ArchiveManifestVerification;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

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
            if (! isset($requestBySegment[$segment->segmentId])) {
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
            try {
                $verifiedContent = ArchiveStoredContentVerifier::verify(
                    $content,
                    $segment->storageObjectReference,
                    $segment->storageObjectVersion,
                    $segment->contentLength,
                    $segment->sha256,
                );
                fclose($verifiedContent->stream);
            } catch (InvalidArgumentException $exception) {
                throw new InvalidArgumentException('Archive manifest object verification failed.', 0, $exception);
            }
        }

        $mandatoryAuditEvidenceReference = $evidence->mandatoryAuditEvidenceReference;
        if ($mandatoryAuditEvidenceReference === null) {
            throw new InvalidArgumentException('Archive manifest verification is incomplete.');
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
            $mandatoryAuditEvidenceReference,
        ));
    }
}
