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
use App\Application\Storage\ObjectStorageMetadataRepository;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStoragePutCoordinator;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageWriteWorkflow;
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
        $scan = new ObjectStorageContentScanResult(ObjectStorageContentScanState::Passed, 'scan:workflow', 'clean');
        $adapter = new WorkflowStorageAdapter;
        $metadata = $this->createMock(ObjectStorageMetadataRepository::class);
        $metadata->expects(self::once())->method('appendVersion')->willReturnCallback(
            function ($storedReference, $storedRequest, $operation, $storedScan, $fileName, $storedContext, $storedActor, $reason) use (
                $reference, $request, $scan, $actor, $context,
            ): int {
                self::assertSame($reference->key(), $storedReference->key());
                self::assertSame($request, $storedRequest);
                self::assertSame(ObjectStorageOperationState::Committed, $operation->state);
                self::assertSame($scan, $storedScan);
                self::assertSame('supporting-document.pdf', $fileName->value);
                self::assertSame($context, $storedContext);
                self::assertSame($actor, $storedActor);
                self::assertSame('retain approved upload evidence', $reason);

                return 4;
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
        self::assertSame($scan, $result->scan);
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
        $metadata = $this->createMock(ObjectStorageMetadataRepository::class);
        $metadata->expects(self::never())->method('appendVersion');

        $this->expectExceptionMessage('Object storage write reference mismatch.');
        $this->workflow($adapter, new ObjectStorageContentScanResult(
            ObjectStorageContentScanState::Passed, 'scan:workflow', 'clean',
        ), $metadata)->write(
            new ObjectStorageAccessRequest($different, CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 'storage.create'),
            $request,
            $content,
            ObjectStorageFileName::fromString('supporting-document.pdf'),
            'application/pdf',
            'reject mismatched reference',
        );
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
        $scan = new ObjectStorageContentScanResult(ObjectStorageContentScanState::Passed, 'scan:recovery', 'clean');
        $adapter = new WorkflowStorageAdapter;
        $metadata = $this->createMock(ObjectStorageMetadataRepository::class);
        $appendCalls = 0;
        $metadata->expects(self::exactly(2))->method('appendVersion')->willReturnCallback(
            function () use (&$appendCalls): int {
                $appendCalls++;
                if ($appendCalls === 1) {
                    throw new RuntimeException('metadata commit interrupted');
                }

                return 1;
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
        self::assertSame(2, $adapter->putCalls);
        self::assertSame([$request->operationId->value, $request->operationId->value], $adapter->operationIds);
    }

    private function workflow(
        WorkflowStorageAdapter $adapter,
        ObjectStorageContentScanResult $scan,
        ObjectStorageMetadataRepository $metadata,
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
                return $this->result;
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
}

final class WorkflowStorageAdapter implements ObjectStorageAdapter
{
    public int $putCalls = 0;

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
}
