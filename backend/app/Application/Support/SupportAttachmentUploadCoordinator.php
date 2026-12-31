<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Storage\ObjectStorageContentValidationFailure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Connects authorized Support quarantine, storage admission, scan evidence and final lifecycle state. */
final readonly class SupportAttachmentUploadCoordinator
{
    public function __construct(
        private AuthorizedSupportAttachmentOperations $operations,
        private SupportAttachmentLedger $attachments,
        private SupportAttachmentScanEvidenceRecorder $scanEvidence,
        private SupportAttachmentStorageWriter $storage,
    ) {}

    public function upload(SupportAttachmentUploadRequest $request): SupportAttachmentUploadResult
    {
        $storageReference = $request->storageAccess->reference->key();
        $this->operations->create(
            $request->attachment, $request->attachmentReference, $request->ticket,
            $request->fileName->value, $request->declaredMediaType, $request->content->contentLength,
            $storageReference, $request->attachmentIdempotencyKey, $request->actor, $request->reason,
            'sha256:'.$request->content->sha256,
        );

        $existing = DB::transaction(fn (): array => $this->attachments->snapshot($request->attachment), 3);
        $this->assertAttachmentBinding($existing, $request, $storageReference);
        if (($existing['state'] ?? null) === SupportAttachmentState::Available->value) {
            if (($existing['content_digest'] ?? null) !== 'sha256:'.$request->content->sha256) {
                throw new InvalidArgumentException('Available Support attachment content conflicts with this upload.');
            }

            return new SupportAttachmentUploadResult(
                $request->attachment, SupportAttachmentState::Available,
                (int) $existing['revision'], null, $request->evidence,
            );
        }
        if (! in_array(($existing['state'] ?? null), [
            SupportAttachmentState::PendingValidation->value,
            SupportAttachmentState::Quarantined->value,
        ], true)) {
            throw new InvalidArgumentException('Support attachment is not available for upload validation.');
        }
        if (($existing['state'] ?? null) === SupportAttachmentState::Quarantined->value) {
            $this->assertQuarantinedContentBinding($existing, $request);
        }
        $expectedRevision = (int) $existing['revision'];

        try {
            $write = $this->storage->write($request);
        } catch (ObjectStorageContentValidationFailure $failure) {
            return DB::transaction(function () use ($failure, $request, $storageReference, $expectedRevision): SupportAttachmentUploadResult {
                $current = $this->attachments->snapshot($request->attachment);
                $this->assertAttachmentBinding($current, $request, $storageReference);
                if ((int) $current['revision'] !== $expectedRevision
                    || ! in_array($current['state'], [SupportAttachmentState::PendingValidation->value,
                        SupportAttachmentState::Quarantined->value], true)) {
                    throw new InvalidArgumentException('Support attachment scan binding is stale.');
                }
                $this->scanEvidence->recordNonPassing(
                    $failure, $request->storageAccess->reference, $request->fileName,
                    $request->declaredMediaType, $request->content->contentLength, $request->content->sha256,
                    $request->attachment, $request->evidence, $expectedRevision, $request->checkedAt,
                    $request->evidenceIdempotencyKey, $request->actor, $request->reason,
                );
                $nextRevision = $current['state'] === SupportAttachmentState::Quarantined->value
                    ? $expectedRevision
                    : $this->operations->transition(
                        $request->attachment, $expectedRevision, SupportAttachmentState::Quarantined,
                        null, $request->actor, $request->reason,
                    );

                return new SupportAttachmentUploadResult(
                    $request->attachment, SupportAttachmentState::Quarantined,
                    $nextRevision, null, $request->evidence,
                );
            }, 3);
        }

        return DB::transaction(function () use ($write, $request, $storageReference, $expectedRevision): SupportAttachmentUploadResult {
            $current = $this->attachments->snapshot($request->attachment);
            $this->assertAttachmentBinding($current, $request, $storageReference);
            if (($current['state'] ?? null) === SupportAttachmentState::Available->value
                && ($current['content_digest'] ?? null) === 'sha256:'.$request->content->sha256) {
                return new SupportAttachmentUploadResult(
                    $request->attachment, SupportAttachmentState::Available,
                    (int) $current['revision'], $write->version, $request->evidence,
                );
            }
            if ((int) ($current['revision'] ?? 0) !== $expectedRevision
                || ! in_array($current['state'] ?? null, [SupportAttachmentState::PendingValidation->value,
                    SupportAttachmentState::Quarantined->value], true)) {
                throw new InvalidArgumentException('Support attachment upload finalization is stale.');
            }
            $this->scanEvidence->record(
                $write, $request->storageAccess->reference, $request->fileName,
                $request->declaredMediaType, $request->content->contentLength, $request->content->sha256,
                $request->attachment, $request->evidence, $expectedRevision, $request->checkedAt,
                $request->evidenceIdempotencyKey, $request->actor, $request->reason,
            );
            $revision = $this->operations->transition(
                $request->attachment, $expectedRevision, SupportAttachmentState::Available,
                'sha256:'.$request->content->sha256, $request->actor, $request->reason,
            );

            return new SupportAttachmentUploadResult(
                $request->attachment, SupportAttachmentState::Available, $revision, $write->version,
                $request->evidence,
            );
        }, 3);
    }

    /** @param array<string,string|int|null> $snapshot */
    private function assertAttachmentBinding(array $snapshot, SupportAttachmentUploadRequest $request, string $storageReference): void
    {
        if (($snapshot['ticket_id'] ?? null) !== $request->ticket->value
            || ($snapshot['attachment_reference'] ?? null) !== $request->attachmentReference
            || ($snapshot['storage_reference'] ?? null) !== $storageReference
            || ($snapshot['filename'] ?? null) !== $request->fileName->value
            || ($snapshot['declared_content_type'] ?? null) !== $request->declaredMediaType
            || ($snapshot['byte_size'] ?? null) !== $request->content->contentLength
            || ($snapshot['content_digest'] ?? null) !== 'sha256:'.$request->content->sha256
            || ! is_int($snapshot['revision'] ?? null)) {
            throw new InvalidArgumentException('Support attachment upload binding is unavailable.');
        }
    }

    /** @param array<string,string|int|null> $snapshot */
    private function assertQuarantinedContentBinding(array $snapshot, SupportAttachmentUploadRequest $request): void
    {
        $expectedDigest = $snapshot['content_digest'] ?? null;
        if (! is_string($expectedDigest)) {
            $evidence = DB::table('support_attachment_validation_evidence')
                ->where('attachment_id', $request->attachment->value)
                ->where('attachment_revision', max(1, (int) $snapshot['revision'] - 1))
                ->orderByDesc('checked_at')->orderByDesc('id')->first();
            if ($evidence === null
                || ! in_array($evidence->scan_outcome, [
                    SupportAttachmentValidationOutcome::Malicious->value,
                    SupportAttachmentValidationOutcome::Unavailable->value,
                ], true)
                || $evidence->actual_filename !== $request->fileName->value
                || $evidence->actual_content_type !== $request->declaredMediaType
                || (int) $evidence->actual_byte_size !== $request->content->contentLength) {
                throw new InvalidArgumentException('Quarantined Support attachment validation binding is unavailable.');
            }
            $expectedDigest = $evidence->content_digest;
        }
        if (! hash_equals($expectedDigest, 'sha256:'.$request->content->sha256)) {
            throw new InvalidArgumentException('Quarantined Support attachment content cannot be replaced during recheck.');
        }
    }
}
