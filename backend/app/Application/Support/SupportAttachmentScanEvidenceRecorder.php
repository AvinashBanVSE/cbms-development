<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageContentValidationFailure;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageWriteResult;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeInterface;
use InvalidArgumentException;

/** Binds durable storage scan evidence to the Support attachment validation ledger. */
final readonly class SupportAttachmentScanEvidenceRecorder
{
    public function __construct(private AuthorizedSupportAttachmentValidationOperations $validation) {}

    public function record(
        ObjectStorageWriteResult $write,
        ObjectStorageReference $reference,
        ObjectStorageFileName $requestedFileName,
        string $declaredMediaType,
        int $contentLength,
        string $sha256,
        CanonicalIdentifier $attachment,
        CanonicalIdentifier $evidence,
        int $attachmentRevision,
        DateTimeInterface $checkedAt,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $scan = $write->scan;
        if ($write->operation->state !== ObjectStorageOperationState::Committed
            || $scan->state !== ObjectStorageContentScanState::Passed
            || $write->operation->reference->key() !== $reference->key()
            || $write->version < 1
            || ! $scan->matchesRequest($reference, $requestedFileName, $declaredMediaType, $contentLength, $sha256)
            || $scan->scannerReference === null || $scan->scannerVersion === null
            || $scan->actualFileName === null || $scan->actualMediaType === null) {
            throw new InvalidArgumentException('Support attachment scan evidence is incomplete or unbound.');
        }
        return $this->validation->record(
            $evidence, $attachment, $attachmentRevision,
            $scan->actualFileName, $scan->actualMediaType, $contentLength, 'sha256:'.$sha256,
            SupportAttachmentValidationOutcome::Clear, $scan->scannerReference, $scan->scannerVersion, $checkedAt,
            $idempotencyKey, $actor, $reason,
        );
    }

    public function recordNonPassing(
        ObjectStorageContentValidationFailure $failure,
        ObjectStorageReference $reference,
        ObjectStorageFileName $requestedFileName,
        string $declaredMediaType,
        int $contentLength,
        string $sha256,
        CanonicalIdentifier $attachment,
        CanonicalIdentifier $evidence,
        int $attachmentRevision,
        DateTimeInterface $checkedAt,
        string $idempotencyKey,
        CanonicalIdentifier $actor,
        string $reason,
    ): CanonicalIdentifier {
        $scan = $failure->scan;
        if ($scan->state === ObjectStorageContentScanState::Passed
            || ! $scan->matchesRequest($reference, $requestedFileName, $declaredMediaType, $contentLength, $sha256)
            || $scan->scannerReference === null || $scan->scannerVersion === null
            || $scan->actualFileName === null || $scan->actualMediaType === null) {
            throw new InvalidArgumentException('Support attachment scan evidence is incomplete or unbound.');
        }
        $outcome = match ($scan->state) {
            ObjectStorageContentScanState::Rejected => SupportAttachmentValidationOutcome::Malicious,
            ObjectStorageContentScanState::Quarantined, ObjectStorageContentScanState::Unavailable => SupportAttachmentValidationOutcome::Unavailable,
            ObjectStorageContentScanState::Passed => throw new InvalidArgumentException('Passed scan cannot be recorded as a failed inspection.'),
        };

        return $this->validation->record(
            $evidence, $attachment, $attachmentRevision,
            $scan->actualFileName, $scan->actualMediaType, $contentLength, 'sha256:'.$sha256,
            $outcome, $scan->scannerReference, $scan->scannerVersion, $checkedAt,
            $idempotencyKey, $actor, $reason,
        );
    }
}
