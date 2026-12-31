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
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievalCoordinator;
use App\Application\Storage\ObjectStorageScannerQualification;
use App\Application\Storage\ObjectStorageScannerQualificationReader;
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
        $authorizationCalls = 0;
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class($authorizationCalls) implements ObjectStorageAccessAuthorizer
            {
                public function __construct(private int &$authorizationCalls) {}

                public function authorize(ObjectStorageAccessRequest $request): void
                {
                    $this->authorizationCalls++;
                }
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $version), $this->qualificationReader(),
        );

        $content = $coordinator->retrieveContent($this->request($reference, $context), 'authorized content read');
        try {
            self::assertSame(2, $authorizationCalls);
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

    public function test_content_with_missing_scanner_identity_is_not_read_or_released(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context,
                $this->version($bytes, 'provider-version:01JCONTENT', scannerReference: null, scannerVersion: null)),
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'reject unbound scan evidence');
            self::fail('Content without scanner identity was released.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage content version is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, $adapter->readCalls);
    }

    public function test_content_with_stale_scanner_qualification_is_not_read_or_released(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $this->version($bytes, 'provider-version:01JCONTENT')),
            new class implements ObjectStorageScannerQualificationReader
            {
                public function current(): ?ObjectStorageScannerQualification
                {
                    return new ObjectStorageScannerQualification('scanner:synthetic', 'v2');
                }
            },
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'reject stale scanner qualification');
            self::fail('Content scanned by an unqualified scanner version was released.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage scanner qualification is stale.', $exception->getMessage());
        }
        self::assertSame(0, $adapter->readCalls);
    }

    public function test_content_without_a_scanner_qualification_reader_is_not_read_or_released(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $this->version($bytes, 'provider-version:01JCONTENT')),
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'reject missing scanner qualification');
            self::fail('Content was released without current scanner qualification evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage scanner qualification is unavailable.', $exception->getMessage());
        }
        self::assertSame(0, $adapter->readCalls);
    }

    public function test_scanner_qualification_change_during_read_prevents_release(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $qualificationCalls = 0;
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $this->version($bytes, 'provider-version:01JCONTENT')),
            new class($qualificationCalls) implements ObjectStorageScannerQualificationReader
            {
                public function __construct(private int &$calls) {}

                public function current(): ?ObjectStorageScannerQualification
                {
                    $this->calls++;

                    return new ObjectStorageScannerQualification('scanner:synthetic', $this->calls === 1 ? 'v1' : 'v2');
                }
            },
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'reject scanner change during read');
            self::fail('Content was released after scanner qualification changed.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage scanner qualification is stale.', $exception->getMessage());
        }
        self::assertFalse(is_resource($adapter->lastStream));
    }

    public function test_content_with_missing_scan_evidence_reference_is_not_read_or_released(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context,
                $this->version($bytes, 'provider-version:01JCONTENT', scanEvidenceReference: null)),
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'reject missing scan evidence');
            self::fail('Content without scan evidence reference was released.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage content version is unavailable.', $exception->getMessage());
        }

        self::assertSame(0, $adapter->readCalls);
    }

    public function test_content_retrieval_rejects_control_characters_in_reason_before_authorization_or_read(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $versionReference = 'provider-version:01JCONTENT';
        $bytes = 'stored object bytes';
        $adapter = new ContentRetrievalAdapter($reference, $versionReference, $bytes);
        $authorizationCalls = 0;
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class($authorizationCalls) implements ObjectStorageAccessAuthorizer
            {
                public function __construct(private int &$authorizationCalls) {}

                public function authorize(ObjectStorageAccessRequest $request): void
                {
                    $this->authorizationCalls++;
                }
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $this->version($bytes, $versionReference)), $this->qualificationReader(),
        );

        foreach (["read\nforged-entry", "read\rforged-entry", "read\0forged-entry", "read\x01forged-entry", "read\x7Fforged-entry"] as $reason) {
            try {
                $coordinator->retrieveContent($this->request($reference, $context), $reason);
                self::fail('A control character was accepted in a retrieval reason.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage content retrieval unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(0, $authorizationCalls);
        self::assertSame(0, $adapter->readCalls);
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
            $this->metadata($reference, $context, $version), $this->qualificationReader(),
        );

        $this->expectExceptionMessage('Object storage content integrity check failed.');
        $coordinator->retrieveContent($this->request($reference, $context), 'reject changed content');
    }

    public function test_content_larger_than_its_authoritative_length_is_rejected_while_streaming(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $version = $this->version('small', 'provider-version:01JCONTENT');
        $adapter = new ContentRetrievalAdapter(
            $reference, 'provider-version:01JCONTENT', str_repeat('x', 131072),
        );
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $version), $this->qualificationReader(),
        );

        $this->expectExceptionMessage('Object storage content integrity check failed.');
        $coordinator->retrieveContent($this->request($reference, $context), 'reject oversized provider content');
    }

    public function test_noncommitted_follow_up_read_closes_its_stream_after_uncertain_read_reconciliation(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $versionReference = 'provider-version:01JCONTENT';
        $adapter = new ContentRetrievalAdapter(
            $reference,
            $versionReference,
            $bytes,
            [ObjectStorageOperationState::Uncertain, ObjectStorageOperationState::Unavailable],
        );
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $this->version($bytes, $versionReference)), $this->qualificationReader(),
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'close rejected provider stream');
            self::fail('A noncommitted provider read was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage content retrieval unavailable.', $exception->getMessage());
        }

        self::assertSame(2, $adapter->readCalls);
        self::assertFalse(is_resource($adapter->lastStream));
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
            $this->metadata($reference, $storedContext, $version), $this->qualificationReader(),
        );

        $this->expectExceptionMessage('Object storage content version is unavailable.');
        $coordinator->retrieveContent($this->request($reference, $requestedContext), 'reject context mismatch');
    }

    public function test_content_is_not_exposed_when_the_current_version_changes_during_retrieval(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $version = $this->version($bytes, 'provider-version:01JCONTENT');
        $nextVersion = new ObjectStorageMetadataVersion(
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 2, null,
            strlen('newer object bytes'), hash('sha256', 'newer object bytes'), 'v1', false, null,
            ObjectStorageOperationState::Committed, ObjectStorageContentScanState::Passed,
            'provider-version:01JCONTENT-2', 'evidence:01JCONTENT-2', 'scan-evidence:01JCONTENT-2',
            'scanner:synthetic', 'v1',
        );
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $version, $nextVersion), $this->qualificationReader(),
        );

        $this->expectExceptionMessage('Object storage content version changed during retrieval.');
        $coordinator->retrieveContent($this->request($reference, $context), 'reject superseded content');
    }

    public function test_content_is_not_exposed_when_scanner_evidence_changes_during_retrieval(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $version = $this->version($bytes, 'provider-version:01JCONTENT');
        $changedEvidence = $this->version(
            $bytes, 'provider-version:01JCONTENT', scannerReference: 'scanner:replacement', scannerVersion: 'v2',
        );
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $version, $changedEvidence), $this->qualificationReader(),
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'reject changed scanner evidence');
            self::fail('Content with changed scanner evidence was released.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage content version changed during retrieval.', $exception->getMessage());
        }

        self::assertSame(1, $adapter->readCalls);
        self::assertFalse(is_resource($adapter->lastStream));
    }

    public function test_content_is_not_exposed_when_scan_record_changes_during_retrieval(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $version = $this->version($bytes, 'provider-version:01JCONTENT');
        $changedEvidence = $this->version(
            $bytes, 'provider-version:01JCONTENT', scanEvidenceReference: 'scan-evidence:replacement',
        );
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $version, $changedEvidence), $this->qualificationReader(),
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'reject changed scan record');
            self::fail('Content with changed scan evidence was released.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage content version changed during retrieval.', $exception->getMessage());
        }

        self::assertSame(1, $adapter->readCalls);
        self::assertFalse(is_resource($adapter->lastStream));
    }

    public function test_content_is_not_exposed_when_access_is_revoked_after_provider_read(): void
    {
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01JCONTENT');
        $context = CanonicalIdentifier::generate();
        $bytes = 'stored object bytes';
        $adapter = new ContentRetrievalAdapter($reference, 'provider-version:01JCONTENT', $bytes);
        $authorizationCalls = 0;
        $coordinator = new ObjectStorageRetrievalCoordinator(
            $adapter,
            new class($authorizationCalls) implements ObjectStorageAccessAuthorizer
            {
                public function __construct(private int &$authorizationCalls) {}

                public function authorize(ObjectStorageAccessRequest $request): void
                {
                    if (++$this->authorizationCalls === 2) {
                        throw new InvalidArgumentException('Storage access was revoked after provider read.');
                    }
                }
            },
            new ObjectStorageCapabilityGuard,
            $this->metadata($reference, $context, $this->version($bytes, 'provider-version:01JCONTENT')),
            $this->qualificationReader(),
        );

        try {
            $coordinator->retrieveContent($this->request($reference, $context), 'reject revoked retrieval');
            self::fail('Content was returned after access was revoked.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Storage access was revoked after provider read.', $exception->getMessage());
        }
        self::assertSame(2, $authorizationCalls);
        self::assertSame(1, $adapter->readCalls);
        self::assertFalse(is_resource($adapter->lastStream));
    }

    private function request(ObjectStorageReference $reference, CanonicalIdentifier $context): ObjectStorageAccessRequest
    {
        return new ObjectStorageAccessRequest($reference, CanonicalIdentifier::generate(), $context, 'storage.retrieve');
    }

    private function version(
        string $bytes,
        string $versionReference,
        ?string $scannerReference = 'scanner:synthetic',
        ?string $scannerVersion = 'v1',
        ?string $scanEvidenceReference = 'scan-evidence:01JCONTENT',
    ): ObjectStorageMetadataVersion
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
            $scanEvidenceReference,
            $scannerReference,
            $scannerVersion,
        );
    }

    private function qualificationReader(): ObjectStorageScannerQualificationReader
    {
        return new class implements ObjectStorageScannerQualificationReader
        {
            public function current(): ?ObjectStorageScannerQualification
            {
                return new ObjectStorageScannerQualification('scanner:synthetic', 'v1');
            }
        };
    }

    private function metadata(
        ObjectStorageReference $reference,
        CanonicalIdentifier $context,
        ObjectStorageMetadataVersion $version,
        ?ObjectStorageMetadataVersion $afterFirstInspection = null,
    ): ObjectStorageMetadataRepository {
        return new class($reference, $context, $version, $afterFirstInspection) implements ObjectStorageMetadataRepository
        {
            private int $inspectionCalls = 0;

            public function __construct(
                private readonly ObjectStorageReference $reference,
                private readonly CanonicalIdentifier $context,
                private readonly ObjectStorageMetadataVersion $version,
                private readonly ?ObjectStorageMetadataVersion $afterFirstInspection,
            ) {}

            public function inspect(ObjectStorageReference $reference, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): ObjectStorageMetadataSnapshot
            {
                $version = $this->inspectionCalls++ > 0 && $this->afterFirstInspection !== null
                    ? $this->afterFirstInspection : $this->version;

                return new ObjectStorageMetadataSnapshot(
                    CanonicalIdentifier::generate(), $this->reference, ObjectStorageLogicalReference::fromReference($this->reference),
                    ObjectStorageObjectKind::Original, 'portal', $this->context, $version->number, $version,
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

            public function appendVersion(ObjectStorageReference $reference, ObjectStoragePutRequest $request, ObjectStorageOperationResult $operation, ObjectStorageContentScanResult $scan, ?ObjectStorageFileName $fileName, string $declaredMediaType, CanonicalIdentifier $context, CanonicalIdentifier $actor, string $reason): int
            {
                throw new InvalidArgumentException('Not used by content retrieval test.');
            }
        };
    }
}

final class ContentRetrievalAdapter implements ObjectStorageAdapter, ObjectStorageContentReader
{
    public int $readCalls = 0;

    /** @var resource|null */
    public mixed $lastStream = null;

    private readonly ObjectStorageAdapterDefinition $adapterDefinition;

    public function __construct(
        private readonly ObjectStorageReference $reference,
        private readonly string $versionReference,
        private readonly string $bytes,
        /** @var list<ObjectStorageOperationState> */
        private readonly array $readStates = [ObjectStorageOperationState::Committed],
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
        $this->lastStream = $stream;

        return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
            $this->readStates[$this->readCalls - 1] ?? ObjectStorageOperationState::Unavailable,
            $this->reference,
            CanonicalIdentifier::generate(),
            $this->versionReference,
            'evidence:01JCONTENT',
        ), $stream);
    }

    public function put(ObjectStoragePutRequest $request, ObjectStoragePutContent $content): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by content retrieval test adapter.');
    }

    public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by content retrieval test adapter.');
    }

    public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        return new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed,
            $this->reference,
            CanonicalIdentifier::generate(),
            $this->versionReference,
            'evidence:01JCONTENT-reconciled',
        );
    }

    public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by content retrieval test adapter.');
    }
}
