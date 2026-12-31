<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\ObjectStorageAccessAuthorizer;
use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageAdapter;
use App\Application\Storage\ObjectStorageAdapterDefinition;
use App\Application\Storage\ObjectStorageContentScanState;
use App\Application\Storage\ObjectStorageMetadataSnapshot;
use App\Application\Storage\ObjectStorageMetadataVersion;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationResult;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutReconciler;
use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageWriteJournal;
use App\Application\Storage\ObjectStorageWriteRecovery;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ObjectStorageWriteRecoveryTest extends TestCase
{
    public function test_recovery_reconstructs_and_reconciles_the_exact_persisted_request(): void
    {
        $reference = ObjectStorageReference::fromStrings('organization.files', 'object:recovery');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $operationId = CanonicalIdentifier::generate();
        $sha256 = hash('sha256', 'persisted content');
        $snapshot = $this->snapshot($reference, $context, $operationId, $sha256, 7);
        $result = new ObjectStorageOperationResult(ObjectStorageOperationState::Committed,
            $reference, $operationId, 'provider-version:recovered', 'provider-evidence:recovered');
        $adapter = new class($result) implements ObjectStorageAdapter, ObjectStoragePutReconciler
        {
            public ?\App\Application\Storage\ObjectStoragePutRequest $request = null;

            public function __construct(private ObjectStorageOperationResult $result) {}

            public function definition(): ObjectStorageAdapterDefinition
            {
                return new ObjectStorageAdapterDefinition('storage.recovery-test', 1, []);
            }

            public function put(\App\Application\Storage\ObjectStoragePutRequest $request,
                \App\Application\Storage\ObjectStoragePutContent $content): ObjectStorageOperationResult
            {
                throw new InvalidArgumentException('Recovery must not submit a new provider write.');
            }

            public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
            {
                throw new InvalidArgumentException('Recovery must use exact operation reconciliation.');
            }

            public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
            {
                throw new InvalidArgumentException('Recovery must not reconcile a generic object reference.');
            }

            public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
            {
                throw new InvalidArgumentException('Recovery must not remove content.');
            }

            public function reconcilePut(\App\Application\Storage\ObjectStoragePutRequest $request): ObjectStorageOperationResult
            {
                $this->request = $request;

                return $this->result;
            }
        };
        $access = new class implements ObjectStorageAccessAuthorizer
        {
            public ?string $purpose = null;
            public int $authorizationCalls = 0;

            public function authorize(ObjectStorageAccessRequest $request): void
            {
                $this->purpose = $request->purpose;
                $this->authorizationCalls++;
            }
        };
        $journal = $this->createMock(ObjectStorageWriteJournal::class);
        $journal->expects(self::once())->method('inspect')->with($reference, $context, $actor, 'recover uncertain upload')
            ->willReturn($snapshot);
        $journal->expects(self::once())->method('reconcileVersion')->with(
            $reference, 7, $result, $context, $actor, 'recover uncertain upload',
        );

        $recovered = (new ObjectStorageWriteRecovery($adapter, $access, $journal))->reconcile(
            new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create'),
            7,
            'recover uncertain upload',
        );

        self::assertSame(ObjectStorageOperationState::Committed, $recovered->state);
        self::assertSame('storage.write.reconcile', $access->purpose);
        self::assertSame(2, $access->authorizationCalls);
        self::assertNotNull($adapter->request);
        self::assertSame($operationId, $adapter->request->operationId);
        self::assertSame($sha256, $adapter->request->sha256);
        self::assertSame(17, $adapter->request->contentLength);
        self::assertSame(ObjectStorageObjectKind::Original, $adapter->request->kind);
    }

    public function test_unavailable_reconciliation_does_not_write_a_terminal_metadata_outcome(): void
    {
        $reference = ObjectStorageReference::fromStrings('organization.files', 'object:unavailable-recovery');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $operationId = CanonicalIdentifier::generate();
        $snapshot = $this->snapshot($reference, $context, $operationId, hash('sha256', 'pending bytes'), 2, 12);
        $unavailable = new ObjectStorageOperationResult(ObjectStorageOperationState::Unavailable,
            $reference, $operationId);
        $adapter = new RecoveryStorageAdapter($unavailable);
        $journal = $this->createMock(ObjectStorageWriteJournal::class);
        $journal->expects(self::once())->method('inspect')->willReturn($snapshot);
        $journal->expects(self::never())->method('reconcileVersion');

        $result = (new ObjectStorageWriteRecovery($adapter, new AllowStorageAccess, $journal))->reconcile(
            new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create'),
            2,
            'retry unavailable evidence lookup',
        );

        self::assertSame(ObjectStorageOperationState::Unavailable, $result->state);
    }

    public function test_revoked_access_after_provider_reconciliation_prevents_metadata_commit(): void
    {
        $reference = ObjectStorageReference::fromStrings('organization.files', 'object:revoked-recovery');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $operationId = CanonicalIdentifier::generate();
        $snapshot = $this->snapshot($reference, $context, $operationId, hash('sha256', 'recoverable bytes'), 5);
        $result = new ObjectStorageOperationResult(ObjectStorageOperationState::Committed,
            $reference, $operationId, 'provider-version:revoked', 'provider-evidence:revoked');
        $adapter = new RecoveryStorageAdapter($result);
        $access = new class implements ObjectStorageAccessAuthorizer
        {
            private int $calls = 0;

            public function authorize(ObjectStorageAccessRequest $request): void
            {
                $this->calls++;
                if ($this->calls === 2) {
                    throw new InvalidArgumentException('Storage recovery authority was revoked.');
                }
            }
        };
        $journal = $this->createMock(ObjectStorageWriteJournal::class);
        $journal->expects(self::once())->method('inspect')->willReturn($snapshot);
        $journal->expects(self::never())->method('reconcileVersion');

        try {
            (new ObjectStorageWriteRecovery($adapter, $access, $journal))->reconcile(
                new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create'),
                5,
                'reject recovery after authority revocation',
            );
            self::fail('Metadata recovery committed after access was revoked during provider reconciliation.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Storage recovery authority was revoked.', $exception->getMessage());
        }
        self::assertSame(1, $adapter->reconcileCalls);
    }

    public function test_stale_or_noncurrent_versions_are_rejected_before_provider_reconciliation(): void
    {
        $reference = ObjectStorageReference::fromStrings('organization.files', 'object:stale-recovery');
        $actor = CanonicalIdentifier::generate();
        $context = CanonicalIdentifier::generate();
        $snapshot = $this->snapshot($reference, $context, CanonicalIdentifier::generate(), hash('sha256', 'old bytes'), 4, 9);
        $adapter = new RecoveryStorageAdapter(new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed, $reference, CanonicalIdentifier::generate(),
        ));
        $journal = $this->createMock(ObjectStorageWriteJournal::class);
        $journal->expects(self::once())->method('inspect')->willReturn($snapshot);

        try {
            (new ObjectStorageWriteRecovery($adapter, new AllowStorageAccess, $journal))->reconcile(
                new ObjectStorageAccessRequest($reference, $actor, $context, 'storage.create'),
                3,
                'reject stale recovery revision',
            );
            self::fail('A stale object storage version was reconciled.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage write recovery version is unavailable or stale.', $exception->getMessage());
        }
        self::assertSame(0, $adapter->reconcileCalls);
    }

    private function snapshot(ObjectStorageReference $reference, CanonicalIdentifier $context,
        CanonicalIdentifier $operation, string $sha256, int $version, int $contentLength = 17): ObjectStorageMetadataSnapshot
    {
        $stored = new ObjectStorageMetadataVersion(
            CanonicalIdentifier::generate(), $operation, $version, null, $contentLength, $sha256, 'object.v1', false,
            null, ObjectStorageOperationState::Uncertain, ObjectStorageContentScanState::Passed,
            null, null, 'scan:stored-recovery', 'scanner:synthetic', 'v1',
        );

        return new ObjectStorageMetadataSnapshot(
            CanonicalIdentifier::generate(), $reference,
            \App\Application\Storage\ObjectStorageLogicalReference::fromReference($reference),
            ObjectStorageObjectKind::Original, 'organization', $context, $version, $stored,
        );
    }
}

final class RecoveryStorageAdapter implements ObjectStorageAdapter, ObjectStoragePutReconciler
{
    public int $reconcileCalls = 0;

    public function __construct(private ObjectStorageOperationResult $result) {}

    public function definition(): ObjectStorageAdapterDefinition
    {
        return new ObjectStorageAdapterDefinition('storage.recovery-test', 1, []);
    }

    public function put(\App\Application\Storage\ObjectStoragePutRequest $request,
        \App\Application\Storage\ObjectStoragePutContent $content): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Recovery must not submit a provider write.');
    }

    public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Recovery must not inspect a generic object.');
    }

    public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Recovery must not reconcile a generic object.');
    }

    public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        throw new InvalidArgumentException('Recovery must not remove an object.');
    }

    public function reconcilePut(\App\Application\Storage\ObjectStoragePutRequest $request): ObjectStorageOperationResult
    {
        $this->reconcileCalls++;

        return $this->result;
    }
}

final class AllowStorageAccess implements ObjectStorageAccessAuthorizer
{
    public function authorize(ObjectStorageAccessRequest $request): void {}
}
