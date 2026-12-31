<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Storage\LocalFilesystemObjectStorageAdapter;
use App\Application\Storage\ObjectStorageCapability;
use App\Application\Storage\ObjectStorageObjectKind;
use App\Application\Storage\ObjectStorageOperationState;
use App\Application\Storage\ObjectStoragePutContent;
use App\Application\Storage\ObjectStoragePutRequest;
use App\Application\Storage\ObjectStorageReference;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LocalFilesystemObjectStorageAdapterTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cbms-object-storage-'.bin2hex(random_bytes(12));
        if (! mkdir($this->root, 0700)) {
            throw new RuntimeException('Test object storage root could not be created.');
        }
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    public function test_capabilities_exclude_encryption_retention_and_delete(): void
    {
        $capabilities = (new LocalFilesystemObjectStorageAdapter($this->root))->definition()->capabilities;

        self::assertContains(ObjectStorageCapability::Create, $capabilities);
        self::assertContains(ObjectStorageCapability::Retrieve, $capabilities);
        self::assertContains(ObjectStorageCapability::VersionIdentification, $capabilities);
        self::assertContains(ObjectStorageCapability::Integrity, $capabilities);
        self::assertContains(ObjectStorageCapability::OutcomeReconciliation, $capabilities);
        self::assertNotContains(ObjectStorageCapability::Encryption, $capabilities);
        self::assertNotContains(ObjectStorageCapability::RetentionHold, $capabilities);
        self::assertNotContains(ObjectStorageCapability::Delete, $capabilities);
    }

    public function test_put_is_idempotent_by_content_and_keeps_prior_versions_readable(): void
    {
        $adapter = new LocalFilesystemObjectStorageAdapter($this->root);
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:01');
        $firstContent = ObjectStoragePutContent::fromBytes('first approved bytes');
        $firstRequest = $this->request($reference, $firstContent);
        $first = $adapter->put($firstRequest, $firstContent);
        $replay = $adapter->put($firstRequest, $firstContent);

        self::assertSame(ObjectStorageOperationState::Committed, $first->state);
        self::assertSame($first->versionReference, $replay->versionReference);
        self::assertSame($first->operationId->value, $replay->operationId->value);
        self::assertSame($first->versionReference, $adapter->inspect($reference)->versionReference);

        $secondContent = ObjectStoragePutContent::fromBytes('second approved bytes');
        $second = $adapter->put($this->request($reference, $secondContent), $secondContent);
        self::assertSame($second->versionReference, $adapter->reconcile($reference)->versionReference);
        self::assertNotSame($first->versionReference, $second->versionReference);
        self::assertSame('first approved bytes', $this->read($adapter, $reference, $first->versionReference));
        self::assertSame('second approved bytes', $this->read($adapter, $reference, $second->versionReference));
    }

    public function test_put_reconciliation_uses_the_exact_operation_record_after_later_writes(): void
    {
        $adapter = new LocalFilesystemObjectStorageAdapter($this->root);
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:reconcile');
        $firstContent = ObjectStoragePutContent::fromBytes('first version');
        $firstRequest = $this->request($reference, $firstContent);
        $first = $adapter->put($firstRequest, $firstContent);
        self::assertSame(ObjectStorageOperationState::Committed, $adapter->reconcilePut($firstRequest)->state);

        $secondContent = ObjectStoragePutContent::fromBytes('second version');
        $adapter->put($this->request($reference, $secondContent), $secondContent);
        $reconciled = $adapter->reconcilePut($firstRequest);
        self::assertSame(ObjectStorageOperationState::Committed, $reconciled->state);
        self::assertSame($first->versionReference, $reconciled->versionReference);
        self::assertSame($firstRequest->operationId->value, $reconciled->operationId->value);
    }

    public function test_operation_identity_cannot_be_reused_for_changed_content(): void
    {
        $adapter = new LocalFilesystemObjectStorageAdapter($this->root);
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:operation-reuse');
        $firstContent = ObjectStoragePutContent::fromBytes('first approved bytes');
        $firstRequest = $this->request($reference, $firstContent);
        $first = $adapter->put($firstRequest, $firstContent);
        $changedContent = ObjectStoragePutContent::fromBytes('changed content bytes');
        $changedRequest = new ObjectStoragePutRequest(
            $reference,
            ObjectStorageObjectKind::Original,
            $changedContent->contentLength,
            $changedContent->sha256,
            'object.v1',
            false,
            operationId: $firstRequest->operationId,
        );

        try {
            $adapter->put($changedRequest, $changedContent);
            self::fail('Changed content reused an existing operation identity.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage operation identity conflicts with request.', $exception->getMessage());
        }
        self::assertSame($first->versionReference, $adapter->inspect($reference)->versionReference);
    }

    public function test_metadata_mismatch_and_encrypted_write_fail_closed(): void
    {
        $adapter = new LocalFilesystemObjectStorageAdapter($this->root);
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:02');
        $content = ObjectStoragePutContent::fromBytes('actual bytes');
        $mismatched = new ObjectStoragePutRequest($reference, ObjectStorageObjectKind::Original,
            12, hash('sha256', 'different bytes'), 'object.v1', false);
        try {
            $adapter->put($mismatched, $content);
            self::fail('Mismatched object bytes were accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Object storage content metadata mismatch.', $exception->getMessage());
        }
        $encrypted = new ObjectStoragePutRequest($reference, ObjectStorageObjectKind::Original,
            $content->contentLength, $content->sha256, 'object.v1', true, 'key:01');
        $this->expectExceptionMessage('Local object storage operation is unsupported.');
        $adapter->put($encrypted, $content);
    }

    public function test_missing_objects_and_delete_remain_explicitly_non_successful(): void
    {
        $adapter = new LocalFilesystemObjectStorageAdapter($this->root);
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:03');

        self::assertSame(ObjectStorageOperationState::NotFound, $adapter->inspect($reference)->state);
        self::assertSame(ObjectStorageOperationState::Rejected, $adapter->remove($reference)->state);
    }

    public function test_archive_storage_is_rejected_without_retention_capability(): void
    {
        $adapter = new LocalFilesystemObjectStorageAdapter($this->root);
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:04');
        $content = ObjectStoragePutContent::fromBytes('archive bytes');
        $request = new ObjectStoragePutRequest($reference, ObjectStorageObjectKind::Archive,
            $content->contentLength, $content->sha256, 'object.v1', false);

        $this->expectExceptionMessage('Local object storage operation is unsupported.');
        $adapter->put($request, $content);
    }

    public function test_tampered_version_is_never_reported_as_committed(): void
    {
        $adapter = new LocalFilesystemObjectStorageAdapter($this->root);
        $reference = ObjectStorageReference::fromStrings('main.portal', 'object:05');
        $content = ObjectStoragePutContent::fromBytes('verified bytes');
        $operation = $adapter->put($this->request($reference, $content), $content);
        $versionDigest = hash('sha256', 'verified bytes');
        $path = $this->root.DIRECTORY_SEPARATOR.hash('sha256', 'main.portal')
            .DIRECTORY_SEPARATOR.hash('sha256', 'object:05').DIRECTORY_SEPARATOR.$versionDigest.'.blob';
        self::assertNotNull($operation->versionReference);
        self::assertSame($versionDigest, substr($operation->versionReference, strlen('sha256:')));
        self::assertNotFalse(file_put_contents($path, 'tampered bytes'));

        $this->expectExceptionMessage('Local object storage content integrity check failed.');
        $adapter->inspect($reference);
    }

    private function request(ObjectStorageReference $reference, ObjectStoragePutContent $content): ObjectStoragePutRequest
    {
        return new ObjectStoragePutRequest($reference, ObjectStorageObjectKind::Original,
            $content->contentLength, $content->sha256, 'object.v1', false);
    }

    private function read(
        LocalFilesystemObjectStorageAdapter $adapter,
        ObjectStorageReference $reference,
        ?string $version,
    ): string {
        self::assertNotNull($version);
        $result = $adapter->readContent($reference, $version);
        self::assertSame(ObjectStorageOperationState::Committed, $result->operation->state);
        self::assertIsResource($result->stream);
        try {
            $bytes = stream_get_contents($result->stream);
            self::assertIsString($bytes);

            return $bytes;
        } finally {
            fclose($result->stream);
        }
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (! is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path.DIRECTORY_SEPARATOR.$entry);
            }
        }
        rmdir($path);
    }
}
