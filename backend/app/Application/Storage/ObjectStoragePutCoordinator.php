<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/**
 * Coordinates provider-neutral object creation after access and content
 * validation. The payload remains outside this boundary; only the typed
 * storage metadata and scanner evidence cross it.
 */
final readonly class ObjectStoragePutCoordinator
{
    public function __construct(
        private ObjectStorageAdapter $adapter,
        private ObjectStorageAccessAuthorizer $access,
        private ObjectStorageContentScanner $scanner,
        private ObjectStorageCapabilityGuard $capabilities,
    ) {}

    public function put(
        ObjectStorageAccessRequest $accessRequest,
        ObjectStoragePutRequest $request,
        ObjectStoragePutContent $content,
        ObjectStorageFileName $fileName,
        string $declaredMediaType,
    ): ObjectStorageOperationResult {
        return $this->execute($accessRequest, $request, $content, $fileName, $declaredMediaType)->operation;
    }

    public function execute(
        ObjectStorageAccessRequest $accessRequest,
        ObjectStoragePutRequest $request,
        ObjectStoragePutContent $content,
        ObjectStorageFileName $fileName,
        string $declaredMediaType,
        ?callable $reserveBeforeDispatch = null,
    ): ObjectStoragePutExecution {
        if ($accessRequest->reference->key() !== $request->reference->key()) {
            throw new InvalidArgumentException('Object storage write reference mismatch.');
        }
        if ($request->contentLength !== $content->contentLength || ! hash_equals($request->sha256, $content->sha256)) {
            throw new InvalidArgumentException('Object storage content metadata mismatch.');
        }
        if ($declaredMediaType === '' || trim($declaredMediaType) !== $declaredMediaType
            || preg_match('/[\x00-\x1F\x7F]/', $declaredMediaType) === 1
            || mb_strlen($declaredMediaType) > 255) {
            throw new InvalidArgumentException('Object storage media type unavailable.');
        }

        $this->access->authorize($accessRequest);
        $required = [
            ObjectStorageCapability::Create,
            ObjectStorageCapability::Integrity,
            ObjectStorageCapability::OutcomeReconciliation,
        ];
        if ($request->encrypted) {
            $required[] = ObjectStorageCapability::Encryption;
        }
        if ($request->kind === ObjectStorageObjectKind::Archive) {
            $required[] = ObjectStorageCapability::LifecycleRestrictions;
            $required[] = ObjectStorageCapability::RetentionHold;
        }
        $this->capabilities->require($this->adapter->definition(), $required);

        $scan = $this->scanner->scan(
            $request->reference,
            $fileName,
            $declaredMediaType,
            $request->contentLength,
            $request->sha256,
            $content,
        );
        if (! $scan->matchesRequest($request->reference, $fileName, $declaredMediaType,
            $request->contentLength, $request->sha256)) {
            throw new InvalidArgumentException('Object storage scan evidence does not match the write request.');
        }
        if ($scan->state !== ObjectStorageContentScanState::Passed) {
            throw new InvalidArgumentException('Object storage content validation unavailable.');
        }

        // Scanning can cross an external boundary or take long enough for a
        // grant to change. Recheck authorization and provider capability after
        // scan completion, immediately before reserving or writing the object.
        $this->access->authorize($accessRequest);
        $this->capabilities->require($this->adapter->definition(), $required);

        $result = null;
        if ($reserveBeforeDispatch !== null) {
            $reserved = $reserveBeforeDispatch(
                new ObjectStorageOperationResult(ObjectStorageOperationState::Uncertain,
                    $request->reference, $request->operationId),
                $scan,
            );
            if ($reserved instanceof ObjectStorageOperationResult) {
                if ($reserved->reference->key() !== $request->reference->key()
                    || $reserved->operationId->value !== $request->operationId->value) {
                    throw new InvalidArgumentException('Object storage write reservation result is unavailable.');
                }
                if ($reserved->state === ObjectStorageOperationState::Committed) {
                    $this->access->authorize($accessRequest);

                    return new ObjectStoragePutExecution($reserved, $scan);
                }
                if ($reserved->state !== ObjectStorageOperationState::Uncertain) {
                    throw new InvalidArgumentException('Object storage write reservation result is unavailable.');
                }
                // A prior durable reservation may already have crossed the
                // provider boundary. Reconcile its exact operation before
                // any new dispatch; an unresolved result is never a retry signal.
                $this->access->authorize($accessRequest);
                $this->capabilities->require($this->adapter->definition(), $required);
                if (! ($this->adapter instanceof ObjectStoragePutReconciler)) {
                    throw new InvalidArgumentException('Object storage write unavailable.');
                }
                $result = $this->adapter->reconcilePut($request);
                $this->assertReference($request, $result);
            } else {
                // Access can be revoked while scanning or reserving durable metadata.
                $this->access->authorize($accessRequest);
                $this->capabilities->require($this->adapter->definition(), $required);
            }
        }

        if ($result === null) {
            $result = $this->adapter->put($request, $content);
            $this->assertReference($request, $result);
            if ($result->state === ObjectStorageOperationState::Uncertain) {
                if (! ($this->adapter instanceof ObjectStoragePutReconciler)) {
                    throw new InvalidArgumentException('Object storage write unavailable.');
                }
                $result = $this->adapter->reconcilePut($request);
                $this->assertReference($request, $result);
            }
        }
        if ($result->state === ObjectStorageOperationState::Committed
            && ($result->versionReference !== 'sha256:'.$request->sha256
                || $result->evidenceReference !== 'sha256:'.$request->sha256)) {
            throw new InvalidArgumentException('Object storage write evidence mismatch.');
        }
        if ($result->state !== ObjectStorageOperationState::Committed) {
            throw new InvalidArgumentException('Object storage write unavailable.');
        }
        // A provider write or reconciliation can take long enough for the
        // caller's authorization to change. Do not return a committed result
        // across a revoked access boundary.
        $this->access->authorize($accessRequest);

        return new ObjectStoragePutExecution($result, $scan);
    }

    private function assertReference(ObjectStoragePutRequest $request, ObjectStorageOperationResult $result): void
    {
        if ($result->reference->key() !== $request->reference->key()) {
            throw new InvalidArgumentException('Object storage write reference mismatch.');
        }
        if ($result->operationId->value !== $request->operationId->value) {
            throw new InvalidArgumentException('Object storage write operation identity mismatch.');
        }
    }
}
