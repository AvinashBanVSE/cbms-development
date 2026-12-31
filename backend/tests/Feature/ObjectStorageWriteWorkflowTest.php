<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\ObjectStorageAccessAuthorizer;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageAdapter;
use App\Application\Storage\ObjectStorageAdapterDefinition;
use App\Application\Storage\ObjectStorageCapability;
use App\Application\Storage\ObjectStorageCapabilityGuard;
use App\Application\Storage\ObjectStorageContentScanResult;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageContentScanner;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageMetadataVersion;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStoragePutCoordinator;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStoragePutReconciler;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageWriteWorkflow;
use App\Application\Storage\ObjectStorageWriteJournal;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ObjectStorageWriteWorkflowTest extends TestCase
{
    public function test_authorized_scanned_write_is_persisted_with_the_same_scan_evidence(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:workflow');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $content = ObjectStoragePutContent::fromBytes('approved content');
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, $content->contentLength,
            $content->sha256, 'object.v1', false,
        );
        $scan = new ObjectStorageContentScanResult(ObjectStorageContentScanState::Passed, 'scan:workflow', 'clean',
            scannerReference: 'scanner:workflow', scannerVersion: 'v1');
        $adapter = new WorkflowStorageAdapter;
        $metadata = $this->createMock(ObjectStorageWriteJournal::class);
        $metadata->expects(self::once())->method('reserveUncertainVersion')->willReturnCallback(
            function ($storedReference, $storedRequest, $storedScan, $fileName, $storedContext, $storedActor, $reason) use (
                $reference, $request, $actor, $context, $adapter,
            ): int {
                self::assertSame(0, $adapter->putCalls, 'The durable write reservation must precede provider dispatch.');
                self::assertSame($reference->key(), $storedReference->key());
                self::assertSame($request, $storedRequest);
                self::assertSame('supporting-document.pdf', $fileName->value);
                self::assertSame(ObjectStorageContentScanState::Passed, $storedScan->state);
                self::assertSame('scan:workflow', $storedScan->evidenceReference);
                self::assertTrue($storedScan->matchesRequest(
                    $reference, $fileName, 'application/pdf', $request->contentLength, $request->sha256,
                ));
                self::assertSame($context, $storedContext);
                self::assertSame($actor, $storedActor);
                self::assertSame('retain approved upload evidence', $reason);

                return 4;
            },
        );
        $metadata->expects(self::once())->method('inspect')->with(
            $reference, $context, $actor, 'retain approved upload evidence',
        )->willReturn($this->snapshot($reference, $context, null, 0));
        $metadata->expects(self::once())->method('reconcileVersion')->willReturnCallback(
            function ($storedReference, $version, $operation, $storedContext, $storedActor, $reason) use (
                $reference, $actor, $context,
            ): void {
                self::assertSame($reference->key(), $storedReference->key());
                self::assertSame(4, $version);
                self::assertSame(ObjectStorageOperationState::Committed, $operation->state);
                self::assertSame($context, $storedContext);
                self::assertSame($actor, $storedActor);
                self::assertSame('retain approved upload evidence', $reason);
            },
        );

        $workflow = $this->workflow($adapter, $scan, $metadata);
        $result = $workflow->write(
            new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create'),
            $request,
            $content,
            ObjectStorageFileName::fromString('supporting-document.pdf'),
            'application/pdf',
            'retain approved upload evidence',
        );

        self::assertSame(4, $result->version);
        self::assertTrue($result->scan->matchesRequest(
            $reference, ObjectStorageFileName::fromString('supporting-document.pdf'),
            'application/pdf', $request->contentLength, $request->sha256,
        ));
        self::assertSame(1, $adapter->putCalls);
    }

    public function test_reference_mismatch_is_rejected_before_provider_or_metadata_calls(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:workflow');
        $different = ObjectStorageReference::fromStrings('main.portal', 'object:other');
        $content = ObjectStoragePutContent::fromBytes('approved content');
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, $content->contentLength,
            $content->sha256, 'object.v1', false,
        );
        $adapter = new WorkflowStorageAdapter;
        $metadata = $this->createMock(ObjectStorageWriteJournal::class);
        $metadata->expects(self::never())->method('reserveUncertainVersion');
        $metadata->expects(self::never())->method('inspect');

        $this->expectExceptionMessage('Object storage write reference mismatch.');
        $this->workflow($adapter, new ObjectStorageContentScanResult(
            ObjectStorageContentScanState::Passed, 'scan:workflow', 'clean',
            scannerReference: 'scanner:workflow', scannerVersion: 'v1',
        ), $metadata)->write(
            new ObjectStorageAccessRequest($different, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'storage.create'),
            $request,
            $content,
            ObjectStorageFileName::fromString('supporting-document.pdf'),
            'application/pdf',
            'reject mismatched reference',
        );
    }

    public function test_write_rejects_control_characters_in_reason_before_scan_or_provider_write(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:workflow-invalid-reason');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $content = ObjectStoragePutContent::fromBytes('approved content');
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, $content->contentLength,
            $content->sha256, 'object.v1', false,
        );
        $adapter = new WorkflowStorageAdapter;
        $metadata = $this->createMock(ObjectStorageWriteJournal::class);
        $metadata->expects(self::never())->method('inspect');
        $metadata->expects(self::never())->method('reserveUncertainVersion');

        $workflow = $this->workflow($adapter, new ObjectStorageContentScanResult(
            ObjectStorageContentScanState::Passed, 'scan:workflow', 'clean',
            scannerReference: 'scanner:workflow', scannerVersion: 'v1',
        ), $metadata);
        foreach (["invalid\r\nreason", "invalid\x01reason", "invalid\x7Freason"] as $reason) {
            try {
                $workflow->write(
                    new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create'),
                    $request, $content, ObjectStorageFileName::fromString('supporting-document.pdf'),
                    'application/pdf', $reason,
                );
                self::fail('A control character was accepted in an object storage write reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage operation reason unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_metadata_failure_can_be_retried_with_the_same_idempotent_provider_operation(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:workflow-recovery');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $content = ObjectStoragePutContent::fromBytes('retry the metadata commit');
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, $content->contentLength,
            $content->sha256, 'object.v1', false,
        );
        $scan = new ObjectStorageContentScanResult(ObjectStorageContentScanState::Passed, 'scan:recovery', 'clean',
            scannerReference: 'scanner:workflow', scannerVersion: 'v1');
        $adapter = new WorkflowStorageAdapter;
        $metadata = $this->createMock(ObjectStorageWriteJournal::class);
        $metadata->expects(self::once())->method('reserveUncertainVersion')->willReturn(1);
        $pending = new ObjectStorageMetadataVersion(
            CanonicalIdentifier::generate(), $request->operationId, 1,
            ObjectStorageFileName::fromString('recovery.pdf'), $request->contentLength, $request->sha256,
            $request->formatVersion, false, null, ObjectStorageOperationState::Uncertain,
            ObjectStorageContentScanState::Passed, null, null, 'scan:recovery',
        );
        $metadata->expects(self::exactly(2))->method('inspect')->willReturnOnConsecutiveCalls(
            $this->snapshot($reference, $context, null, 0),
            $this->snapshot($reference, $context, $pending, 1),
        );
        $reconcileCalls = 0;
        $metadata->expects(self::exactly(2))->method('reconcileVersion')->willReturnCallback(
            function () use (&$reconcileCalls): void {
                $reconcileCalls++;
                if ($reconcileCalls === 1) {
                    throw new RuntimeException('metadata commit interrupted');
                }
            },
        );
        $workflow = $this->workflow($adapter, $scan, $metadata);
        $access = new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create');
        $arguments = [
            $access, $request, $content, ObjectStorageFileName::fromString('recovery.pdf'),
            'application/pdf', 'retry metadata commit with stable operation identity',
        ];

        try {
            $workflow->write(...$arguments);
            self::fail('The interrupted metadata write was reported as committed.');
        } catch (RuntimeException $exception) {
            self::assertSame('metadata commit interrupted', $exception->getMessage());
        }

        $result = $workflow->write(...$arguments);

        self::assertSame(1, $result->version);
        self::assertSame(1, $adapter->putCalls, 'A retry must reconcile the durable operation before any provider write.');
        self::assertSame([$request->operationId->value], $adapter->operationIds);
        self::assertSame(1, $adapter->reconcileCalls);
    }

    public function test_unresolved_recovery_does_not_dispatch_a_second_provider_write(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:workflow-unresolved-recovery');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $content = ObjectStoragePutContent::fromBytes('still uncertain');
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, $content->contentLength,
            $content->sha256, 'object.v1', false,
        );
        $pending = new ObjectStorageMetadataVersion(
            CanonicalIdentifier::generate(), $request->operationId, 1,
            ObjectStorageFileName::fromString('pending.pdf'), $request->contentLength, $request->sha256,
            $request->formatVersion, false, null, ObjectStorageOperationState::Uncertain,
            ObjectStorageContentScanState::Passed, null, null, 'scan:pending',
        );
        $adapter = new WorkflowStorageAdapter(ObjectStorageOperationState::Uncertain);
        $metadata = $this->createMock(ObjectStorageWriteJournal::class);
        $metadata->expects(self::once())->method('inspect')->willReturn($this->snapshot($reference, $context, $pending, 1));
        $metadata->expects(self::never())->method('reserveUncertainVersion');
        $metadata->expects(self::never())->method('reconcileVersion');

        try {
            $this->workflow($adapter, new ObjectStorageContentScanResult(
                ObjectStorageContentScanState::Passed, 'scan:retry', 'clean',
                scannerReference: 'scanner:workflow', scannerVersion: 'v1',
            ), $metadata)->write(
                new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create'),
                $request, $content, ObjectStorageFileName::fromString('pending.pdf'),
                'application/pdf', 'reconcile uncertain provider write',
            );
            self::fail('An uncertain provider operation was treated as permission to retry.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage write unavailable.', $exception->getMessage());
        }

        self::assertSame(0, $adapter->putCalls);
        self::assertSame(1, $adapter->reconcileCalls);
    }

    public function test_replaying_a_committed_operation_returns_its_exact_persisted_version_without_dispatch(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:workflow-committed-replay');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $content = ObjectStoragePutContent::fromBytes('already committed content');
        $request = new ObjectStoragePutRequest(
            $reference, ObjectStorageObjectKind::Original, $content->contentLength,
            $content->sha256, 'object.v1', false,
        );
        $name = ObjectStorageFileName::fromString('committed.pdf');
        $stored = new ObjectStorageMetadataVersion(
            CanonicalIdentifier::generate(), $request->operationId, 9, $name, $request->contentLength,
            $request->sha256, $request->formatVersion, false, null, ObjectStorageOperationState::Committed,
            ObjectStorageContentScanState::Passed, 'provider-version:committed', 'provider-evidence:committed',
            'scan:committed',
            'scanner:workflow', 'v1',
        );
        $adapter = new WorkflowStorageAdapter;
        $metadata = $this->createMock(ObjectStorageWriteJournal::class);
        $metadata->expects(self::once())->method('inspect')->willReturn($this->snapshot($reference, $context, $stored, 9));
        $metadata->expects(self::never())->method('reserveUncertainVersion');
        $metadata->expects(self::never())->method('reconcileVersion');

        $result = $this->workflow($adapter, new ObjectStorageContentScanResult(
            ObjectStorageContentScanState::Passed, 'scan:replay', 'clean',
            scannerReference: 'scanner:workflow', scannerVersion: 'v1',
        ), $metadata)->write(
            new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create'),
            $request, $content, $name, 'application/pdf', 'replay committed operation safely',
        );

        self::assertSame(9, $result->version);
        self::assertSame('provider-version:committed', $result->operation->versionReference);
        self::assertSame(0, $adapter->putCalls);
    }

    private function workflow(
        WorkflowStorageAdapter $adapter,
        ObjectStorageContentScanResult $scan,
        ObjectStorageWriteJournal $metadata,
    ): ObjectStorageWriteWorkflow {
        $scanner = new class($scan) implements ObjectStorageContentScanner
        {
            public function __construct(private readonly ObjectStorageContentScanResult $result) {}

            public function scan(
                ObjectStorageReference $reference,
                ObjectStorageFileName $fileName,
                string $declaredMediaType,
                int $contentLength,
                string $sha256,
                ObjectStoragePutContent $content,
            ): ObjectStorageContentScanResult {
                return ObjectStorageContentScanResult::forRequest(
                    $this->result->state, $this->result->evidenceReference, $this->result->reasonCode,
                    $reference, $fileName, $declaredMediaType, $contentLength, $sha256,
                    $this->result->scannerReference, $this->result->scannerVersion,
                    $this->result->actualFileName, $this->result->actualMediaType,
                );
            }
        };
        $access = new class implements ObjectStorageAccessAuthorizer
        {
            public function authorize(ObjectStorageAccessRequest $request): void {}
        };

        return new ObjectStorageWriteWorkflow(
            new ObjectStoragePutCoordinator($adapter, $access, $scanner, new ObjectStorageCapabilityGuard),
            $metadata,
        );
    }

    private function snapshot(
        ObjectStorageReference $reference,
        CanonicalIdentifier $context,
        ?\App\Application\Storage\ObjectStorageMetadataVersion $version,
        int $currentVersion,
    ): \App\Application\Storage\ObjectStorageMetadataSnapshot {
        return new \App\Application\Storage\ObjectStorageMetadataSnapshot(
            CanonicalIdentifier::generate(), $reference,
            \App\Application\Storage\ObjectStorageLogicalReference::fromReference($reference),
            ObjectStorageObjectKind::Original, 'main', $context, $currentVersion, $version,
        );
    }
}

final class WorkflowStorageAdapter implements ObjectStorageAdapter, ObjectStoragePutReconciler
{
    public int $putCalls = 0;

    public int $reconcileCalls = 0;

    public function __construct(private readonly ObjectStorageOperationState $recoveryState = ObjectStorageOperationState::Committed) {}

    /** @var list<string> */
    public array $operationIds = [];

    public function definition(): ObjectStorageAdapterDefinition
    {
        return new ObjectStorageAdapterDefinition('storage.workflow-test', 1, [
            ObjectStorageCapability::Create,
            ObjectStorageCapability::Integrity,
            ObjectStorageCapability::OutcomeReconciliation,
        ]);
    }

    public function put(ObjectStoragePutRequest $request, ObjectStoragePutContent $content): ObjectStorageOperationResult
    {
        $this->putCalls++;
        $this->operationIds[] = $request->operationId->value;

        return new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed,
            $request->reference,
            $request->operationId,
            'sha256:'.$request->sha256,
            'sha256:'.$request->sha256,
        );
    }

    public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by workflow test adapter.');
    }

    public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by workflow test adapter.');
    }

    public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by workflow test adapter.');
    }

    public function reconcilePut(ObjectStoragePutRequest $request): ObjectStorageOperationResult
    {
        $this->reconcileCalls++;

        return new ObjectStorageOperationResult(
            $this->recoveryState, $request->reference, $request->operationId,
            $this->recoveryState === ObjectStorageOperationState::Committed ? 'sha256:'.$request->sha256 : null,
            $this->recoveryState === ObjectStorageOperationState::Committed ? 'sha256:'.$request->sha256 : null,
        );
    }
}
