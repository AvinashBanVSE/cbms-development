<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\ObjectStorageAccessAuthorizer;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageAdapter;
use App\Application\Storage\ObjectStorageAdapterDefinition;
use App\Application\Storage\ObjectStorageCapability;
use App\Application\Storage\ObjectStorageCapabilityGuard;
use App\Application\Storage\ObjectStorageContentReadResult;
use App\Application\Storage\ObjectStorageContentReader;
use App\Application\Storage\ObjectStorageContentScanResult;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageMetadataRepository;
use App\Application\Storage\ObjectStorageMetadataSnapshot;
use App\Application\Storage\ObjectStorageMetadataVersion;
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievalCoordinator;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ObjectStorageRetrievalCoordinatorTest extends TestCase
{
    public function test_committed_retrieval_requires_authority_and_declared_capabilities(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JRETRIEVE');
        $adapter = new RetrievalAdapter(new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed,
            $reference,
            CanonicalIdentifier::generate(),
            'version:01JRETRIEVE',
            'evidence:01JRETRIEVE',
        ));
        $authorized = false;
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class($authorized) implements ObjectStorageAccessAuthorizer
            {
                public function __construct(private bool &$authorized) {}

                public function authorize(ObjectStorageAccessRequest $request): void
                {
                    $this->authorized = true;
                }
            },
            new ObjectStorageCapabilityGuard,
        );

        $result = $coordinator->retrieve($this->request($reference));

        self::assertTrue($authorized);
        self::assertSame(ObjectStorageOperationState::Committed, $result->state);
        self::assertSame(1, $adapter->inspectCalls);
        self::assertSame(0, $adapter->reconcileCalls);
    }

    public function test_uncertain_retrieval_is_reconciled_before_success(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JRETRIEVE');
        $adapter = new RetrievalAdapter(
            new ObjectStorageOperationResult(ObjectStorageOperationState::Uncertain, $reference, CanonicalIdentifier::generate()),
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed,
                $reference,
                CanonicalIdentifier::generate(),
                'version:01JRETRIEVE',
                'evidence:01JRETRIEVE',
            ),
        );
        $coordinator = $this->coordinator($adapter);

        $result = $coordinator->retrieve($this->request($reference));

        self::assertSame(ObjectStorageOperationState::Committed, $result->state);
        self::assertSame(1, $adapter->inspectCalls);
        self::assertSame(1, $adapter->reconcileCalls);
    }

    public function test_uncertain_retrieval_that_remains_uncertain_is_rejected(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JRETRIEVE');
        $coordinator = $this->coordinator(new RetrievalAdapter(
            new ObjectStorageOperationResult(ObjectStorageOperationState::Uncertain, $reference, CanonicalIdentifier::generate()),
        ));

        $this->expectExceptionMessage('Object storage retrieval unavailable.');

        $coordinator->retrieve($this->request($reference));
    }

    public function test_noncommitted_retrieval_is_rejected(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JRETRIEVE');
        $coordinator = $this->coordinator(new RetrievalAdapter(
            new ObjectStorageOperationResult(ObjectStorageOperationState::NotFound, $reference, CanonicalIdentifier::generate()),
        ));

        $this->expectExceptionMessage('Object storage retrieval unavailable.');

        $coordinator->retrieve($this->request($reference));
    }

    public function test_provider_result_for_another_reference_is_rejected(): void
    {
        $requested = ObjectStorageReference::fromStrings('main.portal', 'object:01JRETRIEVE');
        $returned = ObjectStorageReference::fromStrings('main.portal', 'object:01OTHER');
        $coordinator = $this->coordinator(new RetrievalAdapter(
            new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $returned, CanonicalIdentifier::generate()),
        ));

        $this->expectExceptionMessage('Object storage retrieval reference mismatch.');

        $coordinator->retrieve($this->request($requested));
    }

    public function test_authority_is_rechecked_after_provider_inspection_before_return(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JRETRIEVE');
        $adapter = new RetrievalAdapter(new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed,
            $reference,
            CanonicalIdentifier::generate(),
        ));
        $calls = 0;
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class($calls) implements ObjectStorageAccessAuthorizer
            {
                public function __construct(private int &$calls) {}

                public function authorize(ObjectStorageAccessRequest $request): void
                {
                    $this->calls++;
                    if ($this->calls > 1) {
                        throw new InvalidArgumentException('Storage access revoked.');
                    }
                }
            },
            new ObjectStorageCapabilityGuard,
        );

        $this->expectExceptionMessage('Storage access revoked.');
        $coordinator->retrieve($this->request($reference));
    }

    public function test_missing_adapter_capability_blocks_before_inspection(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JRETRIEVE');
        $adapter = new RetrievalAdapter(
            new ObjectStorageOperationResult(ObjectStorageOperationState::Committed, $reference, CanonicalIdentifier::generate()),
            capabilities: [ObjectStorageCapability::Retrieve, ObjectStorageCapability::Integrity],
        );

        $this->expectExceptionMessage('Required object storage capability unavailable.');

        $this->coordinator($adapter)->retrieve($this->request($reference));
        self::assertSame(0, $adapter->inspectCalls);
    }

    public static function incompleteScanBindings(): array
    {
        return [
            'missing evidence reference' => [null, 'scanner.fixture', 'version.1'],
            'missing scanner identity' => ['scan.fixture', null, 'version.1'],
            'missing scanner version' => ['scan.fixture', 'scanner.fixture', null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('incompleteScanBindings')]
    public function test_content_retrieval_rejects_passed_scan_without_complete_binding(
        ?string $scanEvidenceReference,
        ?string $scannerReference,
        ?string $scannerVersion,
    ): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JRETRIEVE');
        $context = CanonicalIdentifier::generate();
        $actor = CanonicalIdentifier::generate();
        $version = new ObjectStorageMetadataVersion(
            CanonicalIdentifier::generate(), null, 1, null, 0, hash('sha256', ''), 'format.v1', false,
            null, ObjectStorageOperationState::Committed, ObjectStorageContentScanState::Passed,
            'version:01JRETRIEVE', 'evidence:01JRETRIEVE', $scanEvidenceReference, $scannerReference, $scannerVersion,
        );
        $snapshot = new ObjectStorageMetadataSnapshot(
            CanonicalIdentifier::generate(), $reference, ObjectStorageLogicalReference::fromReference($reference),
            ObjectStorageObjectKind::Original, 'main', $context, 1, $version,
        );
        $metadata = new class($snapshot) implements ObjectStorageMetadataRepository
        {
            public function __construct(private ObjectStorageMetadataSnapshot $snapshot) {}

            public function reconcileVersion(
                ObjectStorageReference $reference, int $version, ObjectStorageOperationResult $result,
                CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason,
            ): void {}

            public function history(
                ObjectStorageReference $reference, CanonicalIdentifier $context,
                CanonicalIdentifier $actor, string $reason,
            ): array {
                return [];
            }

            public function inspect(
                ObjectStorageReference $reference, CanonicalIdentifier $context,
                CanonicalIdentifier $actor, string $reason,
            ): ObjectStorageMetadataSnapshot {
                return $this->snapshot;
            }

            public function registerObject(
                ObjectStorageReference $reference, ObjectStorageObjectKind $kind, string $contextKind,
                CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason,
                ?ObjectStorageLogicalReference $logicalReference = null,
            ): CanonicalIdentifier {
                throw new InvalidArgumentException('Not used by retrieval test metadata.');
            }

            public function appendVersion(
                ObjectStorageReference $reference, ObjectStoragePutRequest $request,
                ObjectStorageOperationResult $operation, ObjectStorageContentScanResult $scan,
                ?ObjectStorageFileName $fileName, string $declaredMediaType, CanonicalIdentifier $context,
                CanonicalIdentifier $actor, string $reason,
            ): int {
                throw new InvalidArgumentException('Not used by retrieval test metadata.');
            }
        };
        $adapter = new RetrievalAdapter(new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed, $reference, CanonicalIdentifier::generate(),
            'version:01JRETRIEVE', 'evidence:01JRETRIEVE',
        ));
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $metadata,
        );

        try {
            $coordinator->retrieveContent(new ObjectStorageAccessRequest($reference, $context, $actor, 'storage.retrieve'),
                'reject unbound scan result');
            self::fail('A content version without scan evidence was released.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage content version is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, $adapter->contentReadCalls);
    }

    private function coordinator(RetrievalAdapter $adapter): ObjectStorageRetrievalCoordinator
    {
        return new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
        );
    }

    private function request(ObjectStorageReference $reference): ObjectStorageAccessRequest
    {
        return new ObjectStorageAccessRequest(
            $reference,
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            'storage.retrieve',
        );
    }
}

final class RetrievalAdapter implements ObjectStorageAdapter, ObjectStorageContentReader
{
    public int $inspectCalls = 0;

    public int $reconcileCalls = 0;

    public int $contentReadCalls = 0;

    /** @param list<ObjectStorageCapability>|null $capabilities */
    public function __construct(
        private readonly ObjectStorageOperationResult $inspection,
        private readonly ?ObjectStorageOperationResult $reconciliation = null,
        ?array $capabilities = null,
    ) {
        $this->definition = new ObjectStorageAdapterDefinition(
            'test.retrieval',
            1,
            $capabilities ?? [
                ObjectStorageCapability::Retrieve,
                ObjectStorageCapability::Integrity,
                ObjectStorageCapability::OutcomeReconciliation,
            ],
        );
    }

    private readonly ObjectStorageAdapterDefinition $definition;

    public function definition(): ObjectStorageAdapterDefinition
    {
        return $this->definition;
    }

    public function put(ObjectStoragePutRequest $request, ObjectStoragePutContent $content): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by retrieval test adapter.');
    }

    public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        $this->inspectCalls++;

        return $this->inspection;
    }

    public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        $this->reconcileCalls++;

        return $this->reconciliation ?? $this->inspection;
    }

    public function readContent(ObjectStorageReference $reference, string $versionReference): ObjectStorageContentReadResult
    {
        $this->contentReadCalls++;
        $stream = fopen('php://memory', 'r+');

        return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed, $reference, CanonicalIdentifier::generate(),
            $versionReference, 'evidence:01JRETRIEVE',
        ), $stream);
    }

    public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by retrieval test adapter.');
    }
}
