<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeInterface;
use InvalidArgumentException;

/** Exact caller inputs for a quarantined, scanner-gated Support attachment upload. */
final readonly class SupportAttachmentUploadRequest
{
    public function __construct(
        public CanonicalIdentifier $attachment,
        public string $attachmentReference,
        public CanonicalIdentifier $ticket,
        public ObjectStorageAccessRequest $storageAccess,
        public ObjectStoragePutRequest $storagePut,
        public ObjectStoragePutContent $content,
        public ObjectStorageFileName $fileName,
        public string $declaredMediaType,
        public CanonicalIdentifier $evidence,
        public string $attachmentIdempotencyKey,
        public string $evidenceIdempotencyKey,
        public DateTimeInterface $checkedAt,
        public CanonicalIdentifier $actor,
        public string $reason,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{2,79}$/D', $attachmentReference) !== 1
            || $declaredMediaType === '' || trim($declaredMediaType) !== $declaredMediaType
            || mb_strlen($declaredMediaType) > 150 || preg_match('/[\r\n\x00]/', $declaredMediaType) === 1
            || $content->contentLength < 1 || $content->contentLength > 10_485_760
            || $storageAccess->actor->value !== $actor->value
            || $storageAccess->context->value !== $ticket->value
            || $storageAccess->reference->key() !== $storagePut->reference->key()
            || $storagePut->operationId->value !== $evidence->value
            || $storagePut->contentLength !== $content->contentLength
            || ! hash_equals($storagePut->sha256, $content->sha256)
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\r\n\x00]/', $reason) === 1) {
            throw new InvalidArgumentException('Support attachment upload request is unavailable.');
        }
    }
}
