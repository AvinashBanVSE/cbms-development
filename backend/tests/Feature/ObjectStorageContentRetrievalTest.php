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
use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageMetadataRepository;
use App\Application\Storage\ObjectStorageMetadataSnapshot;
use App\Application\Storage\ObjectStorageMetadataVersion;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievalCoordinator;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ObjectStorageContentRetrievalTest extends TestCase
{
    public function test_authorized_current_scan_passed_content_is_returned_with_verified_bytes(): void
    {
        $bytes = 'stored object bytes';
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $versionReference = 'provider-version:01JCONTENT';
        $version = $this->version($bytes, $versionReference);
        $adapter = new ContentRetrievalAdapter($reference, $versionReference, $bytes);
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
            $this->metadata($reference, $context, $version),
        );

        $content = $coordinator->retrieveContent($this->request($reference, $context), 'authorized content read');
        try {
            self::assertTrue($authorized);
            self::assertSame($bytes, stream_get_contents($content->stream));
            self::assertSame(strlen($bytes), $content->contentLength);
            self::assertSame(hash('sha256', $bytes), $content->sha256);
            self::assertSame($versionReference, $content->versionReference);
            self::assertSame(1, $adapter->readCalls);
        } finally {
            if (is_resource($content->stream)) {
                fclose($content->stream);
            }
        }
    }

    public function test_content_with_a_hash_different_from_the_authoritative_version_is_rejected(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $version = $this->version('authoritative bytes', 'provider-version:01JCONTENT');
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', 'tampered bytes');
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $version),
        );

        $this->expectExceptionMessage('Object storage content integrity check failed.');
        $coordinator->retrieveContent($this->request($reference, $context), 'reject changed content');
    }

    public function test_content_from_a_different_context_is_rejected_before_provider_read(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $requestedContext = CanonicalIdentifier::generate();
        $storedContext = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $version = $this->version($bytes, 'provider-version:01JCONTENT');
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $storedContext, $version),
        );

        $this->expectExceptionMessage('Object storage content version is unavailable.');
        $coordinator->retrieveContent($this->request($reference, $requestedContext), 'reject context mismatch');
    }

    private function request(ObjectStorageReference $reference, CanonicalIdentifier $context): ObjectStorageAccessRequest
    {
        return new ObjectStorageAccessRequest($reference, CanonicalIdentifier::generate(), $context, 'storage.retrieve');
    }

    private function version(string $bytes, string $versionReference): ObjectStorageMetadataVersion
    {
        return new ObjectStorageMetadataVersion(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            1,
            null,
            strlen($bytes),
            hash('sha256', $bytes),
            'v1',
            false,
            null,
            ObjectStorageOperationState::Committed,
            ObjectStorageContentScanState::Passed,
            $versionReference,
            'evidence:01JCONTENT',
            'scan-evidence:01JCONTENT',
        );
    }

    private function metadata(
        ObjectStorageReference $reference,
        CanonicalIdentifier $context,
        ObjectStorageMetadataVersion $version,
    ): ObjectStorageMetadataRepository {
        return new class($reference, $context, $version) implements ObjectStorageMetadataRepository
        {
            public function __construct(
                private readonly ObjectStorageReference $reference,
                private readonly CanonicalIdentifier $context,
                private readonly ObjectStorageMetadataVersion $version,
            ) {}

            public function inspect(ObjectStorageReference $reference, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): ObjectStorageMetadataSnapshot
            {
                return new ObjectStorageMetadataSnapshot(
                    CanonicalIdentifier::generate(), $this->reference, ObjectStorageLogicalReference::fromReference($this->reference),
                    ObjectStorageObjectKind::Original, 'portal', $this->context, 1, $this->version,
                );
            }

            public function reconcileVersion(ObjectStorageReference $reference, int $version, ObjectStorageOperationResult $result, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): void
            {
                throw new InvalidArgumentException('Not used by content retrieval test.');
            }

            public function history(ObjectStorageReference $reference, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): array
            {
                throw new InvalidArgumentException('Not used by content retrieval test.');
            }

            public function registerObject(ObjectStorageReference $reference, ObjectStorageObjectKind $kind, string $contextKind, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason, ?ObjectStorageLogicalReference $logicalReference = null): CanonicalIdentifier
            {
                throw new InvalidArgumentException('Not used by content retrieval test.');
            }

            public function appendVersion(ObjectStorageReference $reference, ObjectStoragePutRequest $request, ObjectStorageOperationResult $operation, ObjectStorageContentScanResult $scan, ?ObjectStorageFileName $fileName, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): int
            {
                throw new InvalidArgumentException('Not used by content retrieval test.');
            }
        };
    }
}

final class ContentRetrievalAdapter implements ObjectStorageAdapter, ObjectStorageContentReader
{
    public int $readCalls = 0;

    private readonly ObjectStorageAdapterDefinition $adapterDefinition;

    public function __construct(
        private readonly ObjectStorageReference $reference,
        private readonly string $versionReference,
        private readonly string $bytes,
    ) {
        $this->adapterDefinition = new ObjectStorageAdapterDefinition('test.content-retrieval', 1, [
            ObjectStorageCapability::Retrieve,
            ObjectStorageCapability::Integrity,
            ObjectStorageCapability::OutcomeReconciliation,
        ]);
    }

    public function definition(): ObjectStorageAdapterDefinition
    {
        return $this->adapterDefinition;
    }

    public function readContent(ObjectStorageReference $reference, string $versionReference): ObjectStorageContentReadResult
    {
        $this->readCalls++;
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $this->bytes);
        rewind($stream);

        return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed,
            $this->reference,
            CanonicalIdentifier::generate(),
            $this->versionReference,
            'evidence:01JCONTENT',
        ), $stream);
    }

    public function put(ObjectStoragePutRequest $request): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by content retrieval test adapter.');
    }

    public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by content retrieval test adapter.');
    }

    public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by content retrieval test adapter.');
    }

    public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by content retrieval test adapter.');
    }
}
