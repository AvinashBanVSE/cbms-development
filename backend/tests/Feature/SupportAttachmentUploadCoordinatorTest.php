<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageContentScanResult;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageContentValidationFailure;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageWriteResult;
use App\Application\Support\AuthorizedSupportAttachmentOperations;
use App\Application\Support\AuthorizedSupportAttachmentValidationOperations;
use App\Application\Support\SupportAttachmentLedger;
use App\Application\Support\SupportAttachmentScanEvidenceRecorder;
use App\Application\Support\SupportAttachmentState;
use App\Application\Support\SupportAttachmentStorageWriter;
use App\Application\Support\SupportAttachmentUploadCoordinator;
use App\Application\Support\SupportAttachmentUploadRequest;
use App\Application\Support\SupportAttachmentValidationEvidenceLedger;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class SupportAttachmentUploadCoordinatorTest extends TestCase implements AuthorityChangeGuard
{
    use DatabaseTransactions;

    /** @var list<string> */
    private array $operations = [];

    public function test_upload_request_binds_storage_operation_identity_to_scan_evidence(): void
    {
        [, , , , , $request] = $this->fixture(ObjectStorageContentScanState::Passed);

        $this->expectExceptionMessage('Support attachment upload request is unavailable.');
        new SupportAttachmentUploadRequest(
            $request->attachment, $request->attachmentReference, $request->ticket,
            $request->storageAccess, $request->storagePut, $request->content,
            $request->fileName, $request->declaredMediaType, CanonicalIdentifier::generate(),
            $request->attachmentIdempotencyKey, $request->evidenceIdempotencyKey,
            $request->checkedAt, $request->actor, $request->reason,
        );
    }

    public function test_clear_scan_records_evidence_and_makes_the_exact_attachment_available(): void
    {
        [$ticket, $actor, $attachment, $content, $reference, $request] = $this->fixture(ObjectStorageContentScanState::Passed);
        $writer = new SupportUploadWriter($request, ObjectStorageContentScanState::Passed);
        $coordinator = $this->coordinator($writer);

        $result = $coordinator->upload($request);

        self::assertSame(SupportAttachmentState::Available, $result->state);
        self::assertSame(2, $result->revision);
        self::assertSame(1, $result->storageVersion);
        self::assertSame(1, $writer->calls);
        self::assertSame('available', DB::table('support_ticket_attachments')->where('id', $attachment->value)->value('state'));
        self::assertSame('clear', DB::table('support_attachment_validation_evidence')
            ->where('id', $result->scanEvidence->value)->value('scan_outcome'));
        self::assertSame(['support_attachments.create', 'support_attachments.validate', 'support_attachments.transition'], $this->operations);
    }

    public function test_rejected_scan_records_malicious_evidence_and_quarantines_without_storage_commit(): void
    {
        [, , $attachment, , , $request] = $this->fixture(ObjectStorageContentScanState::Rejected);
        $writer = new SupportUploadWriter($request, ObjectStorageContentScanState::Rejected);
        $coordinator = $this->coordinator($writer);

        $result = $coordinator->upload($request);

        self::assertSame(SupportAttachmentState::Quarantined, $result->state);
        self::assertSame(2, $result->revision);
        self::assertNull($result->storageVersion);
        self::assertSame(1, $writer->calls);
        self::assertSame('quarantined', DB::table('support_ticket_attachments')->where('id', $attachment->value)->value('state'));
        self::assertSame('malicious', DB::table('support_attachment_validation_evidence')
            ->where('id', $result->scanEvidence->value)->value('scan_outcome'));
        self::assertSame(['support_attachments.create', 'support_attachments.validate', 'support_attachments.transition'], $this->operations);
    }

    public function test_successful_upload_replay_returns_existing_available_revision_without_rewriting_storage(): void
    {
        [, , , , , $request] = $this->fixture(ObjectStorageContentScanState::Passed);
        $writer = new SupportUploadWriter($request, ObjectStorageContentScanState::Passed);
        $coordinator = $this->coordinator($writer);

        $first = $coordinator->upload($request);
        $second = $coordinator->upload($request);

        self::assertSame(SupportAttachmentState::Available, $second->state);
        self::assertSame($first->revision, $second->revision);
        self::assertSame(1, $writer->calls);
    }

    public function test_quarantined_attachment_recheck_rejects_replacement_bytes_before_storage_write(): void
    {
        [, , $attachment, $content, $reference, $request] = $this->fixture(ObjectStorageContentScanState::Rejected);
        $initialWriter = new SupportUploadWriter($request, ObjectStorageContentScanState::Rejected);
        $coordinator = $this->coordinator($initialWriter);
        self::assertSame(SupportAttachmentState::Quarantined, $coordinator->upload($request)->state);

        $replacement = ObjectStoragePutContent::fromBytes(str_repeat('x', $content->contentLength));
        $replacementEvidence = CanonicalIdentifier::generate();
        $replacementRequest = new SupportAttachmentUploadRequest(
            $request->attachment, $request->attachmentReference, $request->ticket,
            $request->storageAccess,
            new ObjectStoragePutRequest($reference, $request->storagePut->kind,
                $replacement->contentLength, $replacement->sha256, $request->storagePut->formatVersion,
                $request->storagePut->encrypted, $request->storagePut->encryptionKeyReference,
                $replacementEvidence),
            $replacement, $request->fileName, $request->declaredMediaType, $replacementEvidence,
            $request->attachmentIdempotencyKey, 'attachment-recheck-replacement-key-1',
            $request->checkedAt, $request->actor, 'attempt replacement after quarantine',
        );
        $retryWriter = new SupportUploadWriter($replacementRequest, ObjectStorageContentScanState::Passed);

        try {
            $this->coordinator($retryWriter)->upload($replacementRequest);
            self::fail('Quarantined attachment accepted replacement content.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('content cannot be replaced', $exception->getMessage());
        }

        self::assertSame(0, $retryWriter->calls);
        self::assertSame('quarantined', DB::table('support_ticket_attachments')->where('id', $attachment->value)->value('state'));
    }

    public function test_quarantined_attachment_can_become_available_after_same_content_passes_recheck(): void
    {
        [, , $attachment, $content, $reference, $request] = $this->fixture(ObjectStorageContentScanState::Rejected);
        $this->coordinator(new SupportUploadWriter($request, ObjectStorageContentScanState::Rejected))->upload($request);
        $recheckEvidence = CanonicalIdentifier::generate();
        $recheck = new SupportAttachmentUploadRequest(
            $request->attachment, $request->attachmentReference, $request->ticket,
            $request->storageAccess,
            new ObjectStoragePutRequest($reference, $request->storagePut->kind,
                $content->contentLength, $content->sha256, $request->storagePut->formatVersion,
                $request->storagePut->encrypted, $request->storagePut->encryptionKeyReference,
                $recheckEvidence),
            $content, $request->fileName, $request->declaredMediaType, $recheckEvidence,
            $request->attachmentIdempotencyKey, 'attachment-recheck-passing-key-1',
            $request->checkedAt, $request->actor, 'recheck same support attachment content',
        );
        $writer = new SupportUploadWriter($recheck, ObjectStorageContentScanState::Passed);

        $result = $this->coordinator($writer)->upload($recheck);

        self::assertSame(SupportAttachmentState::Available, $result->state);
        self::assertSame(3, $result->revision);
        self::assertSame(1, $writer->calls);
        self::assertSame('available', DB::table('support_ticket_attachments')->where('id', $attachment->value)->value('state'));
    }

    public function test_transient_storage_failure_leaves_pending_attachment_retryable(): void
    {
        [, , $attachment, , , $request] = $this->fixture(ObjectStorageContentScanState::Passed);
        $delegate = new SupportUploadWriter($request, ObjectStorageContentScanState::Passed);
        $writer = new FailOnceSupportUploadWriter($delegate);
        $coordinator = $this->coordinator($writer);

        try {
            $coordinator->upload($request);
            self::fail('A transient storage failure was ignored.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('temporary provider outage', $exception->getMessage());
        }
        self::assertSame('pending_validation', DB::table('support_ticket_attachments')->where('id', $attachment->value)->value('state'));

        $result = $coordinator->upload($request);

        self::assertSame(SupportAttachmentState::Available, $result->state);
        self::assertSame(2, $writer->calls);
        self::assertSame(1, $delegate->calls);
    }

    public function test_pending_attachment_idempotency_rejects_replacement_content_after_storage_failure(): void
    {
        [, , $attachment, $content, $reference, $request] = $this->fixture(ObjectStorageContentScanState::Passed);
        $writer = new FailOnceSupportUploadWriter(new SupportUploadWriter($request, ObjectStorageContentScanState::Passed));
        $coordinator = $this->coordinator($writer);
        try {
            $coordinator->upload($request);
            self::fail('The synthetic transient failure was ignored.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('temporary provider outage', $exception->getMessage());
        }

        $replacement = ObjectStoragePutContent::fromBytes(str_repeat('r', $content->contentLength));
        $replacementEvidence = CanonicalIdentifier::generate();
        $replacementRequest = new SupportAttachmentUploadRequest(
            $request->attachment, $request->attachmentReference, $request->ticket,
            $request->storageAccess,
            new ObjectStoragePutRequest($reference, $request->storagePut->kind,
                $replacement->contentLength, $replacement->sha256, $request->storagePut->formatVersion,
                $request->storagePut->encrypted, $request->storagePut->encryptionKeyReference,
                $replacementEvidence),
            $replacement, $request->fileName, $request->declaredMediaType, $replacementEvidence,
            $request->attachmentIdempotencyKey, 'attachment-pending-replacement-key-1',
            $request->checkedAt, $request->actor, 'reject changed pending upload content',
        );

        try {
            $coordinator->upload($replacementRequest);
            self::fail('Pending attachment accepted replacement content under the original idempotency key.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Support attachment idempotency binding conflicts.', $exception->getMessage());
        }

        self::assertSame(1, $writer->calls);
        self::assertSame('pending_validation', DB::table('support_ticket_attachments')->where('id', $attachment->value)->value('state'));
        self::assertSame('sha256:'.$content->sha256,
            DB::table('support_ticket_attachments')->where('id', $attachment->value)->value('content_digest'));
    }

    public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void
    {
        SecurityChangeFence::assertHeld();
        if (($after['record_family'] ?? null) !== 'support') {
            throw new InvalidArgumentException('Support upload authority binding unavailable.');
        }
        $this->operations[] = $operation;
    }

    private function fixture(ObjectStorageContentScanState $state): array
    {
        $ticket = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $attachment = CanonicalIdentifier::generate();
        DB::transaction(fn () => (new SupportTicketLedger)->materializeSubmitted(
            $ticket, 'TKT-UPLOAD-1', 'question', 'Attachment upload', 'Details.',
            'requester-upload-1', 'account-upload-1', 'organization-upload-1', 'unit-upload-1',
            'provider-upload-1', 'provider-upload-1', 'ticket-upload-key-1', $actor, 'create upload test ticket',
        ));
        $content = ObjectStoragePutContent::fromBytes('private attachment');
        $reference = ObjectStorageReference::fromStrings('support.ticket', 'attachment:upload-1');
        $evidence = CanonicalIdentifier::generate();
        $request = new SupportAttachmentUploadRequest(
            $attachment, 'ATT-UPLOAD-1', $ticket,
            new ObjectStorageAccessRequest($reference, $actor, $ticket, 'support.attachment.upload'),
            new ObjectStoragePutRequest($reference, ObjectStorageObjectKind::Original,
                $content->contentLength, $content->sha256, 'attachment.v1', false,
                operationId: $evidence),
            $content, ObjectStorageFileName::fromString('trace.txt'), 'text/plain',
            $evidence, 'attachment-upload-key-1', 'attachment-scan-key-1',
            CarbonImmutable::now('UTC'), $actor, 'validate support attachment upload',
        );

        return [$ticket, $actor, $attachment, $content, $reference, $request];
    }

    private function coordinator(SupportUploadWriter $writer): SupportAttachmentUploadCoordinator
    {
        $attachments = new SupportAttachmentLedger;
        $operations = new AuthorizedSupportAttachmentOperations($attachments, $this);
        $validation = new AuthorizedSupportAttachmentValidationOperations(
            new SupportAttachmentValidationEvidenceLedger, $attachments, $this,
        );
        return new SupportAttachmentUploadCoordinator(
            $operations, $attachments, new SupportAttachmentScanEvidenceRecorder($validation), $writer,
        );
    }
}

final class SupportUploadWriter implements SupportAttachmentStorageWriter
{
    public int $calls = 0;

    public function __construct(
        private readonly SupportAttachmentUploadRequest $request,
        private readonly ObjectStorageContentScanState $state,
    ) {}

    public function write(SupportAttachmentUploadRequest $request): ObjectStorageWriteResult
    {
        $this->calls++;
        $sameRequest = $this->request->attachment->value === $request->attachment->value
            && $this->request->storageAccess->reference->key() === $request->storageAccess->reference->key();
        if (! $sameRequest) {
            throw new InvalidArgumentException('Support upload writer request binding unavailable.');
        }
        $scan = ObjectStorageContentScanResult::forRequest(
            $this->state,
            'scan:support-upload',
            $this->state === ObjectStorageContentScanState::Rejected ? 'malware_detected' : 'clean',
            $request->storageAccess->reference, $request->fileName, $request->declaredMediaType,
            $request->content->contentLength, $request->content->sha256,
            'scanner:synthetic', 'v1', $request->fileName->value, $request->declaredMediaType,
        );
        if ($this->state !== ObjectStorageContentScanState::Passed) {
            throw new ObjectStorageContentValidationFailure($scan);
        }
        $version = 'sha256:'.$request->content->sha256;
        return new ObjectStorageWriteResult(
            new ObjectStorageOperationResult(ObjectStorageOperationState::Committed,
                $request->storageAccess->reference, $request->storagePut->operationId, $version, $version),
            $scan, 1,
        );
    }
}

final class FailOnceSupportUploadWriter implements SupportAttachmentStorageWriter
{
    public int $calls = 0;

    public function __construct(private readonly SupportAttachmentStorageWriter $delegate) {}

    public function write(SupportAttachmentUploadRequest $request): ObjectStorageWriteResult
    {
        $this->calls++;
        if ($this->calls === 1) {
            throw new InvalidArgumentException('temporary provider outage');
        }

        return $this->delegate->write($request);
    }
}
