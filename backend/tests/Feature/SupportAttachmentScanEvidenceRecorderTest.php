<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Authorization\AuthorityChangeGuard;
use App\Application\Storage\ObjectStorageContentScanResult;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageContentValidationFailure;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageWriteResult;
use App\Application\Support\AuthorizedSupportAttachmentValidationOperations;
use App\Application\Support\SupportAttachmentLedger;
use App\Application\Support\SupportAttachmentScanEvidenceRecorder;
use App\Application\Support\SupportAttachmentValidationEvidenceLedger;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class SupportAttachmentScanEvidenceRecorderTest extends TestCase
{
    public function test_incomplete_scanner_identity_is_rejected_before_support_evidence_is_written(): void
    {
        $reference = ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST');
        $fileName = ObjectStorageFileName::fromString('trace.txt');
        $digest = hash('sha256', 'test');
        $scan = ObjectStorageContentScanResult::forRequest(
            ObjectStorageContentScanState::Passed, 'scan:01JTEST', 'clean', $reference,
            $fileName, 'text/plain', 4, $digest,
            'scanner:synthetic', 'v1',
        );
        $write = new ObjectStorageWriteResult(
            new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $reference, CanonicalIdentifier::generate()),
            $scan,
            1,
        );
        $authority = new class implements AuthorityChangeGuard {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void {}
        };
        $validation = new AuthorizedSupportAttachmentValidationOperations(
            new SupportAttachmentValidationEvidenceLedger(), new SupportAttachmentLedger(), $authority,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Support attachment scan evidence is incomplete or unbound.');
        (new SupportAttachmentScanEvidenceRecorder($validation))->record(
            $write, $reference, $fileName, 'text/plain', 4, $digest,
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 1, new DateTimeImmutable(),
            'attachment-scan-test-1', CanonicalIdentifier::generate(), 'record scanner evidence',
        );
    }

    public function test_non_passing_storage_scan_evidence_is_bound_before_support_persistence(): void
    {
        $reference = ObjectStorageReference::fromStrings('support.ticket', 'attachment:01JTEST');
        $fileName = ObjectStorageFileName::fromString('trace.txt');
        $digest = hash('sha256', 'test');
        $scan = ObjectStorageContentScanResult::forRequest(
            ObjectStorageContentScanState::Rejected, 'scan:01JTEST', 'malware_detected', $reference,
            $fileName, 'text/plain', 4, $digest,
        );
        $authority = new class implements AuthorityChangeGuard {
            public function verify(string $operation, ?CanonicalIdentifier $actor, array $before, array $after, string $reason): void {}
        };
        $validation = new AuthorizedSupportAttachmentValidationOperations(
            new SupportAttachmentValidationEvidenceLedger(), new SupportAttachmentLedger(), $authority,
        );

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Support attachment scan evidence is incomplete or unbound.');
        (new SupportAttachmentScanEvidenceRecorder($validation))->recordNonPassing(
            new ObjectStorageContentValidationFailure($scan), $reference, $fileName,
            'text/plain', 4, $digest, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            1, new DateTimeImmutable(), 'attachment-scan-rejected-1', CanonicalIdentifier::generate(),
            'record rejected scanner evidence',
        );
    }
}
