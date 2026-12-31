<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\ObjectStorageAccessAuthorizer;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageAdapter;
use App\Application\Storage\ObjectStorageAdapterDefinition;
use App\Application\Storage\ObjectStorageCapability;
use App\Application\Storage\ObjectStorageCapabilityGuard;
use App\Application\Storage\ObjectStorageContentScanner;
use App\Application\Storage\ObjectStorageContentScanResult;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageContentValidationFailure;
use App\Application\Storage\ObjectStorageFileName;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutCoordinator;
use App\Application\Storage\ObjectStoragePutReconciler;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;
use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ObjectStoragePutCoordinatorTest extends TestCase
{
    public function test_put_requires_a_passed_scan_before_calling_the_adapter(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Committed, $reference));
        $scanner = new PutScanner(new ObjectStorageContentScanResult(
            ObjectStorageContentScanState::Rejected,
            'scan:01JPUT',
            'malware_detected',
        ));

        try {
            $this->coordinator($adapter, $scanner)->put(
                $this->accessRequest($reference),
                $this->request($reference),
                $this->content(),
                ObjectStorageFileName::fromString('invoice.pdf'),
                'application/pdf',
            );
            self::fail('A rejected scan proceeded to the adapter.');
        } catch (ObjectStorageContentValidationFailure $failure) {
            self::assertSame('Object storage content validation unavailable.', $failure->getMessage());
            self::assertSame(ObjectStorageContentScanState::Rejected, $failure->scan->state);
            self::assertSame('scan:01JPUT', $failure->scan->evidenceReference);
        }

        self::assertSame(0, $adapter->putCalls);
        self::assertSame(1, $scanner->scanCalls);
    }

    public function test_put_rejects_control_characters_in_declared_media_type_before_scan_or_write(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Committed, $reference));
        $scanner = new PutScanner($this->passedScan());

        foreach (["application/pdf\r\nX-Injected: yes", "application/pdf\0"] as $mediaType) {
            try {
                $this->coordinator($adapter, $scanner)->put(
                    $this->accessRequest($reference), $this->request($reference), $this->content(),
                    ObjectStorageFileName::fromString('invoice.pdf'), $mediaType,
                );
                self::fail('A control character was accepted in the declared media type.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage media type unavailable.', $exception->getMessage());
            }
        }

        self::assertSame(0, $scanner->scanCalls);
        self::assertSame(0, $adapter->putCalls);
    }

    public function test_scan_evidence_factory_rejects_invalid_media_type_bindings(): void
    {
        $reference = $this->reference();
        $fileName = ObjectStorageFileName::fromString('invoice.pdf');

        foreach (["application/pdf\r", str_repeat('a', 256)] as $mediaType) {
            try {
                ObjectStorageContentScanResult::forRequest(
                    ObjectStorageContentScanState::Passed,
                    'scan:invalid-media',
                    'clean',
                    $reference,
                    $fileName,
                    $mediaType,
                    12,
                    hash('sha256', 'invoice data'),
                );
                self::fail('Invalid declared media type was accepted in scan evidence.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Object storage scan request unavailable.', $exception->getMessage());
            }
        }
    }

    public function test_committed_put_returns_only_after_authorization_scan_and_capability_checks(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Committed, $reference));
        $scanner = new PutScanner($this->passedScan());
        $coordinator = $this->coordinator($adapter, $scanner);

        $result = $coordinator->put(
            $this->accessRequest($reference),
            $this->request($reference),
            $this->content(),
            ObjectStorageFileName::fromString('invoice.pdf'),
            'application/pdf',
        );

        self::assertSame(ObjectStorageOperationState::Committed, $result->state);
        self::assertSame(1, $adapter->putCalls);
        self::assertSame(1, $scanner->scanCalls);
        self::assertSame(hash('sha256', str_repeat('x', 128)), $scanner->contentSha256);
        self::assertSame($scanner->contentSha256, $adapter->contentSha256);
    }

    public function test_authorization_is_rechecked_after_scan_before_provider_write(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Committed, $reference));
        $authorizer = new RevocableObjectStorageAccessAuthorizer;
        $scanner = new class($authorizer, $reference) implements ObjectStorageContentScanner
        {
            public function __construct(
                private readonly RevocableObjectStorageAccessAuthorizer $authorizer,
                private readonly ObjectStorageReference $reference,
            ) {}

            public function scan(
                ObjectStorageReference $reference,
                ObjectStorageFileName $fileName,
                string $declaredMediaType,
                int $contentLength,
                string $sha256,
                \App\Application\Storage\ObjectStoragePutContent $content,
            ): ObjectStorageContentScanResult {
                $this->authorizer->revoke();

                return ObjectStorageContentScanResult::forRequest(
                    ObjectStorageContentScanState::Passed,
                    'scan:revoked-during-scan',
                    'clean',
                    $this->reference,
                    $fileName,
                    $declaredMediaType,
                    $contentLength,
                    $sha256,
                    'scanner:synthetic',
                    'v1',
                );
            }
        };
        $coordinator = new ObjectStoragePutCoordinator($adapter, $authorizer, $scanner,
            new ObjectStorageCapabilityGuard);

        try {
            $coordinator->put($this->accessRequest($reference), $this->request($reference), $this->content(),
                ObjectStorageFileName::fromString('invoice.pdf'), 'application/pdf');
            self::fail('A provider write proceeded after access was revoked during scan.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Storage authority was revoked during storage operation.', $exception->getMessage());
        }

        self::assertSame(2, $authorizer->calls);
        self::assertSame(0, $adapter->putCalls);
    }

    public function test_authorization_is_rechecked_after_provider_write_before_returning_commit(): void
    {
        $reference = $this->reference();
        $authorizer = new RevocableObjectStorageAccessAuthorizer;
        $adapter = new PutAdapter(
            $this->operationResult(ObjectStorageOperationState::Committed, $reference),
            afterPut: static fn () => $authorizer->revoke(),
        );
        $coordinator = new ObjectStoragePutCoordinator($adapter, $authorizer, new PutScanner($this->passedScan()),
            new ObjectStorageCapabilityGuard);

        try {
            $coordinator->put(
                $this->accessRequest($reference), $this->request($reference), $this->content(),
                ObjectStorageFileName::fromString('invoice.pdf'), 'application/pdf',
            );
            self::fail('A committed write result was returned after access was revoked by the provider call.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Storage authority was revoked during storage operation.', $exception->getMessage());
        }

        self::assertSame(1, $adapter->putCalls);
        self::assertSame(3, $authorizer->calls);
    }

    public function test_authorization_is_rechecked_after_put_reconciliation_before_returning_commit(): void
    {
        $reference = $this->reference();
        $authorizer = new RevocableObjectStorageAccessAuthorizer;
        $adapter = new PutAdapter(
            $this->operationResult(ObjectStorageOperationState::Uncertain, $reference),
            $this->operationResult(ObjectStorageOperationState::Committed, $reference),
            afterReconcilePut: static fn () => $authorizer->revoke(),
        );
        $coordinator = new ObjectStoragePutCoordinator($adapter, $authorizer, new PutScanner($this->passedScan()),
            new ObjectStorageCapabilityGuard);

        try {
            $coordinator->put(
                $this->accessRequest($reference), $this->request($reference), $this->content(),
                ObjectStorageFileName::fromString('invoice.pdf'), 'application/pdf',
            );
            self::fail('A reconciled write result was returned after access was revoked during reconciliation.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Storage authority was revoked during storage operation.', $exception->getMessage());
        }

        self::assertSame(1, $adapter->putCalls);
        self::assertSame(1, $adapter->reconcileCalls);
        self::assertSame(3, $authorizer->calls);
    }

    public function test_put_rejects_passed_scan_evidence_bound_to_another_filename(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Committed, $reference));
        $scanner = new class($reference) implements ObjectStorageContentScanner
        {
            public function __construct(private readonly ObjectStorageReference $reference) {}

            public function scan(
                ObjectStorageReference $reference,
                ObjectStorageFileName $fileName,
                string $declaredMediaType,
                int $contentLength,
                string $sha256,
                \App\Application\Storage\ObjectStoragePutContent $content,
            ): ObjectStorageContentScanResult {
                return ObjectStorageContentScanResult::forRequest(
                    ObjectStorageContentScanState::Passed, 'scan:wrong-name', 'clean', $this->reference,
                    ObjectStorageFileName::fromString('different.pdf'), $declaredMediaType, $contentLength, $sha256,
                    'scanner:synthetic', 'v1',
                );
            }
        };

        try {
            $this->coordinator($adapter, $scanner)->put(
                $this->accessRequest($reference), $this->request($reference), $this->content(),
                ObjectStorageFileName::fromString('invoice.pdf'), 'application/pdf',
            );
            self::fail('A scan for a different filename was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage scan evidence does not match the write request.', $exception->getMessage());
        }
        self::assertSame(0, $adapter->putCalls);
    }

    public function test_put_rejects_unbound_passed_scan_evidence(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Committed, $reference));
        $scanner = new PutScanner($this->passedScan(), bindResult: false);

        try {
            $this->coordinator($adapter, $scanner)->put(
                $this->accessRequest($reference), $this->request($reference), $this->content(),
                ObjectStorageFileName::fromString('invoice.pdf'), 'application/pdf',
            );
            self::fail('An unbound passed scan result was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage scan evidence does not match the write request.', $exception->getMessage());
        }
        self::assertSame(0, $adapter->putCalls);
    }

    public function test_metadata_must_match_the_exact_rewindable_content_before_scan_or_write(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Committed, $reference));
        $scanner = new PutScanner($this->passedScan());
        $request = new ObjectStoragePutRequest($reference, ObjectStorageObjectKind::Original,
            127, hash('sha256', str_repeat('x', 127)), 'object.v1', false);

        $this->expectExceptionMessage('Object storage content metadata mismatch.');
        $this->coordinator($adapter, $scanner)->put(
            $this->accessRequest($reference), $request, $this->content(),
            ObjectStorageFileName::fromString('invoice.pdf'), 'application/pdf',
        );
    }

    public function test_uncertain_put_is_reconciled_before_success(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter(
            $this->operationResult(ObjectStorageOperationState::Uncertain, $reference),
            $this->operationResult(ObjectStorageOperationState::Committed, $reference),
        );

        $result = $this->coordinator($adapter, new PutScanner($this->passedScan()))->put(
            $this->accessRequest($reference),
            $this->request($reference),
            $this->content(),
            ObjectStorageFileName::fromString('invoice.pdf'),
            'application/pdf',
        );

        self::assertSame(ObjectStorageOperationState::Committed, $result->state);
        self::assertSame(1, $adapter->reconcileCalls);
        self::assertSame($this->request($reference)->sha256, $adapter->reconciledRequest?->sha256);
    }

    public function test_provider_result_must_preserve_the_request_operation_identity(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter(
            $this->operationResult(ObjectStorageOperationState::Committed, $reference),
            bindOperationIdentity: false,
        );

        $this->expectExceptionMessage('Object storage write operation identity mismatch.');
        $this->coordinator($adapter, new PutScanner($this->passedScan()))->put(
            $this->accessRequest($reference),
            $this->request($reference),
            $this->content(),
            ObjectStorageFileName::fromString('invoice.pdf'),
            'application/pdf',
        );
    }

    public function test_uncertain_put_cannot_be_confirmed_by_another_versions_evidence(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter(
            $this->operationResult(ObjectStorageOperationState::Uncertain, $reference),
            new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed,
                $reference,
                CanonicalIdentifier::generate(),
                'sha256:'.str_repeat('a', 64),
                'sha256:'.str_repeat('a', 64),
            ),
        );

        $this->expectExceptionMessage('Object storage write evidence mismatch.');
        $this->coordinator($adapter, new PutScanner($this->passedScan()))->put(
            $this->accessRequest($reference), $this->request($reference), $this->content(),
            ObjectStorageFileName::fromString('invoice.pdf'), 'application/pdf',
        );
    }

    public function test_direct_committed_put_rejects_provider_evidence_for_different_content(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter(new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed,
            $reference,
            CanonicalIdentifier::generate(),
            'sha256:'.str_repeat('a', 64),
            'sha256:'.str_repeat('a', 64),
        ));

        $this->expectExceptionMessage('Object storage write evidence mismatch.');
        $this->coordinator($adapter, new PutScanner($this->passedScan()))->put(
            $this->accessRequest($reference), $this->request($reference), $this->content(),
            ObjectStorageFileName::fromString('invoice.pdf'), 'application/pdf',
        );
    }

    public function test_unresolved_put_outcome_is_rejected(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Uncertain, $reference));

        $this->expectExceptionMessage('Object storage write unavailable.');

        $this->coordinator($adapter, new PutScanner($this->passedScan()))->put(
            $this->accessRequest($reference),
            $this->request($reference),
            $this->content(),
            ObjectStorageFileName::fromString('invoice.pdf'),
            'application/pdf',
        );
    }

    public function test_archive_put_requires_retention_and_lifecycle_capabilities(): void
    {
        $reference = $this->reference();
        $adapter = new PutAdapter(
            $this->operationResult(ObjectStorageOperationState::Committed, $reference),
            capabilities: [
                ObjectStorageCapability::Create,
                ObjectStorageCapability::Integrity,
                ObjectStorageCapability::OutcomeReconciliation,
            ],
        );

        $this->expectExceptionMessage('Required object storage capability unavailable.');

        $this->coordinator($adapter, new PutScanner($this->passedScan()))->put(
            $this->accessRequest($reference),
            $this->request($reference, ObjectStorageObjectKind::Archive),
            $this->content(),
            ObjectStorageFileName::fromString('archive.pdf'),
            'application/pdf',
        );
    }

    public function test_access_and_put_references_must_match(): void
    {
        $requested = $this->reference('object:01JPUT');
        $other = $this->reference('object:01OTHER');
        $adapter = new PutAdapter($this->operationResult(ObjectStorageOperationState::Committed, $requested));

        $this->expectExceptionMessage('Object storage write reference mismatch.');

        $this->coordinator($adapter, new PutScanner($this->passedScan()))->put(
            $this->accessRequest($requested),
            $this->request($other),
            $this->content(),
            ObjectStorageFileName::fromString('invoice.pdf'),
            'application/pdf',
        );
    }

    private function coordinator(PutAdapter $adapter, PutScanner $scanner): ObjectStoragePutCoordinator
    {
        return new ObjectStoragePutCoordinator(
            $adapter,
            new class implements ObjectStorageAccessAuthorizer
            {
                public function authorize(ObjectStorageAccessRequest $request): void {}
            },
            $scanner,
            new ObjectStorageCapabilityGuard,
        );
    }

    private function accessRequest(ObjectStorageReference $reference): ObjectStorageAccessRequest
    {
        return new ObjectStorageAccessRequest(
            $reference,
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            'storage.create',
        );
    }

    private function request(
        ObjectStorageReference $reference,
        ObjectStorageObjectKind $kind = ObjectStorageObjectKind::Original,
    ): ObjectStoragePutRequest {
        return new ObjectStoragePutRequest(
            $reference,
            $kind,
            128,
            hash('sha256', str_repeat('x', 128)),
            'object.v1',
            false,
        );
    }

    private function reference(string $stableId = 'object:01JPUT'): ObjectStorageReference
    {
        return ObjectStorageReference::fromStrings('main.portal', $stableId);
    }

    private function passedScan(): ObjectStorageContentScanResult
    {
        return new ObjectStorageContentScanResult(ObjectStorageContentScanState::Passed, 'scan:01JPUT', 'clean',
            scannerReference: 'scanner:synthetic', scannerVersion: 'v1');
    }

    private function content(): ObjectStoragePutContent
    {
        return ObjectStoragePutContent::fromBytes(str_repeat('x', 128));
    }

    private function operationResult(ObjectStorageOperationState $state, ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        $digest = $state === ObjectStorageOperationState::Committed
            ? 'sha256:'.hash('sha256', str_repeat('x', 128))
            : null;

        return new ObjectStorageOperationResult($state, $reference, CanonicalIdentifier::generate(), $digest, $digest);
    }
}

final class RevocableObjectStorageAccessAuthorizer implements ObjectStorageAccessAuthorizer
{
    public int $calls = 0;

    private bool $revoked = false;

    public function authorize(ObjectStorageAccessRequest $request): void
    {
        $this->calls++;
        if ($this->revoked) {
            throw new InvalidArgumentException('Storage authority was revoked during storage operation.');
        }
    }

    public function revoke(): void
    {
        $this->revoked = true;
    }
}

final class PutScanner implements ObjectStorageContentScanner
{
    public int $scanCalls = 0;

    public ?string $contentSha256 = null;

    public function __construct(
        private readonly ObjectStorageContentScanResult $result,
        private readonly bool $bindResult = true,
    ) {}

    public function scan(
        ObjectStorageReference $reference,
        ObjectStorageFileName $fileName,
        string $declaredMediaType,
        int $contentLength,
        string $sha256,
        ObjectStoragePutContent $content,
    ): ObjectStorageContentScanResult {
        $this->scanCalls++;
        $stream = $content->stream();
        try {
            $bytes = stream_get_contents($stream);
            $this->contentSha256 = is_string($bytes) ? hash('sha256', $bytes) : null;
        } finally {
            fclose($stream);
        }

        if (! $this->bindResult) {
            return $this->result;
        }

        return ObjectStorageContentScanResult::forRequest(
            $this->result->state, $this->result->evidenceReference, $this->result->reasonCode,
            $reference, $fileName, $declaredMediaType, $contentLength, $sha256,
            $this->result->scannerReference, $this->result->scannerVersion,
            $this->result->actualFileName, $this->result->actualMediaType,
        );
    }
}

final class PutAdapter implements ObjectStorageAdapter, ObjectStoragePutReconciler
{
    public int $putCalls = 0;

    public ?string $contentSha256 = null;

    public int $reconcileCalls = 0;

    public ?ObjectStoragePutRequest $reconciledRequest = null;

    /** @param list<ObjectStorageCapability>|null $capabilities */
    public function __construct(
        private readonly ObjectStorageOperationResult $putResult,
        private readonly ?ObjectStorageOperationResult $reconciliation = null,
        ?array $capabilities = null,
        private readonly bool $bindOperationIdentity = true,
        private readonly ?Closure $afterPut = null,
        private readonly ?Closure $afterReconcilePut = null,
    ) {
        $this->definition = new ObjectStorageAdapterDefinition(
            'test.put',
            1,
            $capabilities ?? [
                ObjectStorageCapability::Create,
                ObjectStorageCapability::Integrity,
                ObjectStorageCapability::OutcomeReconciliation,
                ObjectStorageCapability::LifecycleRestrictions,
                ObjectStorageCapability::RetentionHold,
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
        $this->putCalls++;
        $stream = $content->stream();
        try {
            $bytes = stream_get_contents($stream);
            $this->contentSha256 = is_string($bytes) ? hash('sha256', $bytes) : null;
        } finally {
            fclose($stream);
        }
        if ($this->afterPut !== null) {
            ($this->afterPut)();
        }

        if (! $this->bindOperationIdentity) {
            return $this->putResult;
        }

        return new ObjectStorageOperationResult(
            $this->putResult->state,
            $this->putResult->reference,
            $request->operationId,
            $this->putResult->versionReference,
            $this->putResult->evidenceReference,
        );
    }

    public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by put test adapter.');
    }

    public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        $this->reconcileCalls++;

        return $this->reconciliation ?? $this->putResult;
    }

    public function reconcilePut(ObjectStoragePutRequest $request): ObjectStorageOperationResult
    {
        $this->reconcileCalls++;
        $this->reconciledRequest = $request;
        if ($this->afterReconcilePut !== null) {
            ($this->afterReconcilePut)();
        }
        if ($this->reconciliation !== null) {
            $version = $this->reconciliation->versionReference
                ?? ($this->reconciliation->state === ObjectStorageOperationState::Committed
                    ? 'sha256:'.$request->sha256 : null);
            $evidence = $this->reconciliation->evidenceReference
                ?? ($this->reconciliation->state === ObjectStorageOperationState::Committed
                    ? 'sha256:'.$request->sha256 : null);

            return new ObjectStorageOperationResult(
                $this->reconciliation->state,
                $this->reconciliation->reference,
                $request->operationId,
                $version,
                $evidence,
            );
        }

        return new ObjectStorageOperationResult(
            $this->putResult->state,
            $this->putResult->reference,
            $request->operationId,
            $this->putResult->versionReference,
            $this->putResult->evidenceReference,
        );
    }

    public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Not used by put test adapter.');
    }
}
