<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Storage\ObjectStorageAccessAuthorizer;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageAdapter;
use App\Application\Storage\ObjectStorageAdapterDefinition;
use App\Application\Storage\ObjectStorageCapability;
use App\Application\Storage\ObjectStorageCapabilityGuard;
use App\Application\Storage\ObjectStorageContentReadResult;
use App\Application\Storage\ObjectStorageContentReader;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageMetadataRepository;
use App\Application\Storage\ObjectStorageMetadataSnapshot;
use App\Application\Storage\ObjectStorageMetadataVersion;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievalCoordinator;
use App\Application\Storage\ObjectStorageScannerQualification;
use App\Application\Storage\ObjectStorageScannerQualificationReader;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Application\Support\AuthorizedSupportAttachmentDownloadOperations;
use App\Application\Support\SupportAttachmentLedger;
use App\Application\Support\SupportAttachmentState;
use App\Application\Support\SupportAttachmentValidationEvidenceLedger;
use App\Application\Support\SupportAttachmentValidationOutcome;
use App\Application\Support\SupportTicketLedger;
use App\Shared\Identity\CanonicalIdentifier;
use App\Shared\Security\SecurityChangeFence;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

final class AuthorizedSupportAttachmentDownloadOperationsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_available_attachment_with_exact_ticket_binding_retrieves_storage(): void
    {
        $ticket = CanonicalIdentifier::generate();
        $attachment = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $tickets = new SupportTicketLedger;
        $attachments = new SupportAttachmentLedger;
        $evidence = new SupportAttachmentValidationEvidenceLedger;
        $adapter = new class implements ObjectStorageAdapter
        {
            public function definition(): ObjectStorageAdapterDefinition
            {
                return new ObjectStorageAdapterDefinition('test', 1, [
                    ObjectStorageCapability::Retrieve,
                    ObjectStorageCapability::Integrity,
                    ObjectStorageCapability::OutcomeReconciliation,
                ]);
            }

            public function put(ObjectStoragePutRequest $request, ObjectStoragePutContent $content): ObjectStorageOperationResult
            {
                throw new InvalidArgumentException('not a put');
            }

            public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
            {
                return new ObjectStorageOperationResult(
                    ObjectStorageOperationState::Committed, $reference, CanonicalIdentifier::generate(),
                );
            }

            public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
            {
                return $this->inspect($reference);
            }

            public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
            {
                throw new InvalidArgumentException('not a remove');
            }
        };
        $retrieval = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
        );
        $authority = new class implements AuthorityChangeGuard
        {
            public int $transactionLevel = 0;
            public int $calls = 0;
            public bool $denyOnSecondCall = false;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->calls++;
                $this->transactionLevel = DB::transactionLevel();
                if ($operation !== 'support_attachments.download'
                    || ($after['ticket_id'] ?? null) === null
                    || ($after['purpose'] ?? null) !== 'support.attachment.download') {
                    throw new InvalidArgumentException('Support attachment download binding unavailable.');
                }
                if ($this->denyOnSecondCall && $this->calls === 2) {
                    throw new InvalidArgumentException('Support attachment authority was revoked during retrieval.');
                }
            }
        };
        $operations = new AuthorizedSupportAttachmentDownloadOperations($attachments, $authority, $retrieval);

        DB::transaction(function () use ($tickets, $attachments, $evidence, $ticket, $attachment, $actor, $operations, $authority): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000017', 'question', 'Download ticket', 'Details.',
                'requester-17', 'account-17', 'organization-17', 'unit-17', 'provider-17', 'provider-17',
                'support-download-ticket-key-17', $actor, 'materialize download ticket',
            );
            $attachments->materializePendingValidation(
                $attachment, 'ATT-000023', $ticket, 'trace.txt', 'text/plain', 64,
                'quarantine:attachment-23', 'support-attachment-key-23', $actor, 'quarantine download attachment',
            );
            $evidence->record(
                CanonicalIdentifier::generate(), $attachment, 1, 'trace.txt', 'text/plain', 64, 'sha256:pqr',
                SupportAttachmentValidationOutcome::Clear, 'scanner-23', 'v1', CarbonImmutable::now(),
                'support-attachment-validation-key-24', $actor, 'record downloadable attachment evidence',
            );
            $attachments->transition(
                $attachment, 1, SupportAttachmentState::Available, 'sha256:pqr', $actor,
                'make downloadable attachment available',
            );

            $result = $operations->retrieve($attachment, $ticket, $actor, 'download exact attachment');
            self::assertSame('quarantine:attachment-23', $result->reference->key());
            self::assertSame(2, $authority->calls);

            // Revoke Support authority at the response-boundary check, after
            // the storage coordinator has completed provider inspection.
            $authority->calls = 0;
            $authority->denyOnSecondCall = true;
            try {
                $operations->retrieve($attachment, $ticket, $actor, 'download exact attachment after revocation');
                self::fail('A retrieval must not return after Support authority is revoked.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Support attachment authority was revoked during retrieval.', $exception->getMessage());
            }
        });
        self::assertSame(3, $authority->transactionLevel);
    }

    public function test_unvalidated_attachment_content_is_not_retrievable(): void
    {
        $ticket = CanonicalIdentifier::generate();
        $attachment = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $tickets = new SupportTicketLedger;
        $attachments = new SupportAttachmentLedger;
        $operations = new AuthorizedSupportAttachmentDownloadOperations(
            $attachments,
            $this->createMock(AuthorityChangeGuard::class),
            new ObjectStorageRetrievalCoordinator(
                $this->createMock(ObjectStorageAdapter::class),
                $this->createMock(ObjectStorageAccessAuthorizer::class),
                new ObjectStorageCapabilityGuard,
            ),
        );

        $this->expectExceptionMessage('unavailable for download');
        DB::transaction(function () use ($tickets, $attachments, $ticket, $attachment, $actor, $operations): void {
            $tickets->materializeSubmitted(
                $ticket, 'TKT-000018', 'question', 'Unvalidated download', 'Details.',
                'requester-18', 'account-18', 'organization-18', 'unit-18', 'provider-18', 'provider-18',
                'support-download-ticket-key-18', $actor, 'materialize unvalidated download ticket',
            );
            $attachments->materializePendingValidation(
                $attachment, 'ATT-000024', $ticket, 'trace.txt', 'text/plain', 64,
                'quarantine:attachment-24', 'support-attachment-key-25', $actor, 'quarantine unvalidated attachment',
            );
            $operations->retrieveContent($attachment, $ticket, $actor, 'reject unvalidated content download');
        });
    }

    public function test_available_attachment_returns_integrity_checked_content_after_support_authorization(): void
    {
        $ticket = CanonicalIdentifier::generate();
        $attachment = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $reference = ObjectStorageReference::fromStrings('support.ticket', 'attachment:content-1');
        $bytes = 'verified support attachment';
        $versionReference = 'provider-version:support-content-1';
        $version = new ObjectStorageMetadataVersion(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 1,
            ObjectStorageFileName::fromString('trace.txt'), strlen($bytes), hash('sha256', $bytes),
            'attachment.v1', false, null, ObjectStorageOperationState::Committed,
            ObjectStorageContentScanState::Passed, $versionReference,
            'write-evidence:support-content-1', 'scan-evidence:support-content-1',
            'scanner:support-test', 'v1',
        );
        $metadata = new class($reference, $ticket, $version) implements ObjectStorageMetadataRepository
        {
            public function __construct(
                private readonly ObjectStorageReference $reference,
                private readonly CanonicalIdentifier $ticket,
                private readonly ObjectStorageMetadataVersion $version,
            ) {}

            public function reconcileVersion(ObjectStorageReference $reference, int $number,
                ObjectStorageOperationResult $result, CanonicalIdentifier $context,
                CanonicalIdentifier $actor, string $reason): void {}

            public function history(ObjectStorageReference $reference, CanonicalIdentifier $context,
                CanonicalIdentifier $actor, string $reason): array { return [$this->version]; }

            public function inspect(ObjectStorageReference $reference, CanonicalIdentifier $context,
                CanonicalIdentifier $actor, string $reason): ObjectStorageMetadataSnapshot
            {
                return new ObjectStorageMetadataSnapshot(
                    CanonicalIdentifier::generate(), $this->reference,
                    ObjectStorageLogicalReference::fromReference($this->reference),
                    ObjectStorageObjectKind::Original, 'support.ticket', $this->ticket, 1, $this->version,
                );
            }

            public function registerObject(ObjectStorageReference $reference, ObjectStorageObjectKind $kind,
                string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor,
                string $reason, ?ObjectStorageLogicalReference $logicalReference = null): CanonicalIdentifier
            { throw new InvalidArgumentException('unused'); }

            public function appendVersion(ObjectStorageReference $reference, ObjectStoragePutRequest $request,
                ObjectStorageOperationResult $operation, \App\Application\Storage\ObjectStorageContentScanResult $scan,
                ?ObjectStorageFileName $fileName, string $declaredMediaType, CanonicalIdentifier $context,
                CanonicalIdentifier $actor, string $reason): int
            { throw new InvalidArgumentException('unused'); }
        };
        $adapter = new class($reference, $versionReference, $bytes) implements ObjectStorageAdapter, ObjectStorageContentReader
        {
            public function __construct(
                private readonly ObjectStorageReference $reference,
                private readonly string $versionReference,
                private readonly string $bytes,
            ) {}

            public function definition(): ObjectStorageAdapterDefinition
            {
                return new ObjectStorageAdapterDefinition('test', 1, [ObjectStorageCapability::Retrieve,
                    ObjectStorageCapability::Integrity, ObjectStorageCapability::OutcomeReconciliation]);
            }
            public function put(ObjectStoragePutRequest $request, ObjectStoragePutContent $content): ObjectStorageOperationResult
            { throw new InvalidArgumentException('unused'); }
            public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
            { return new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $reference,
                CanonicalIdentifier::generate(), $this->versionReference, 'read-evidence:support-content-1'); }
            public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
            { return $this->inspect($reference); }
            public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
            { throw new InvalidArgumentException('unused'); }
            public function readContent(ObjectStorageReference $reference, string $versionReference): ObjectStorageContentReadResult
            {
                $stream = fopen('php://temp', 'w+b');
                fwrite($stream, $this->bytes);
                rewind($stream);
                return new ObjectStorageContentReadResult($this->inspect($reference), $stream);
            }
        };
        $retrieval = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            { public function authorize(ObjectStorageAccessRequest $request): void {} },
            new ObjectStorageCapabilityGuard,
            $metadata,
            new class implements ObjectStorageScannerQualificationReader
            {
                public function current(): ?ObjectStorageScannerQualification
                {
                    return new ObjectStorageScannerQualification('scanner-content-1', 'v1');
                }
            },
        );
        $authority = new class implements AuthorityChangeGuard
        {
            public int $calls = 0;

            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before,
                array $after, string $reason): void
            {
                SecurityChangeFence::assertHeld();
                $this->calls++;
                if ($operation !== 'support_attachments.download'
                    || ($after['ticket_id'] ?? null) !== ($before['ticket_id'] ?? null)) {
                    throw new InvalidArgumentException('Support attachment download binding unavailable.');
                }
            }
        };
        $operations = new AuthorizedSupportAttachmentDownloadOperations(new SupportAttachmentLedger, $authority, $retrieval);
        DB::transaction(function () use ($ticket, $attachment, $actor, $reference, $bytes, $operations): void {
            (new SupportTicketLedger)->materializeSubmitted(
                $ticket, 'TKT-CONTENT-1', 'question', 'Content ticket', 'Details.',
                'requester-content-1', 'account-content-1', 'organization-content-1', 'unit-content-1',
                'provider-content-1', 'provider-content-1', 'support-content-ticket-key-1', $actor, 'create content ticket',
            );
            $ledger = new SupportAttachmentLedger;
            $ledger->materializePendingValidation($attachment, 'ATT-CONTENT-1', $ticket, 'trace.txt', 'text/plain',
                strlen($bytes), $reference->key(), 'support-content-attachment-key-1', $actor, 'stage content attachment');
            (new SupportAttachmentValidationEvidenceLedger)->record(
                CanonicalIdentifier::generate(), $attachment, 1, 'trace.txt', 'text/plain', strlen($bytes),
                'sha256:'.hash('sha256', $bytes), SupportAttachmentValidationOutcome::Clear,
                'scanner-content-1', 'v1', CarbonImmutable::now(), 'support-content-scan-key-1',
                $actor, 'record content scan evidence',
            );
            $ledger->transition($attachment, 1, SupportAttachmentState::Available,
                'sha256:'.hash('sha256', $bytes), $actor, 'make content available');
        });

        $content = $operations->retrieveContent($attachment, $ticket, $actor, 'download verified content');
        try {
            self::assertSame($reference->key(), $content->reference->key());
            self::assertSame($bytes, stream_get_contents($content->stream));
            self::assertSame(strlen($bytes), $content->contentLength);
            self::assertSame(2, $authority->calls);
        } finally {
            if (is_resource($content->stream)) {
                fclose($content->stream);
            }
        }
    }
}
