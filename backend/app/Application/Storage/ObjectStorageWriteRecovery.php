<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Reconciles one durable uncertain write against its exact stored request and current access. */
final readonly class ObjectStorageWriteRecovery
{
    public function __construct(
        private ObjectStorageAdapter $adapter,
        private ObjectStorageAccessAuthorizer $access,
        private ObjectStorageMetadataRepository $journal,
    ) {}

    public function reconcile(
        ObjectStorageAccessRequest $request,
        int $version,
        string $reason,
    ): ObjectStorageOperationResult {
        if ($version < 1 || $reason === '' || $reason !== trim($reason) || mb_strlen($reason) > 500
            || ! ($this->adapter instanceof ObjectStoragePutReconciler)
            || ! ($this->journal instanceof ObjectStorageWriteJournal)) {
            throw new InvalidArgumentException('Object storage write recovery unavailable.');
        }
        $this->access->authorize(new ObjectStorageAccessRequest(
            $request->reference, $request->actor, $request->context, 'storage.write.reconcile'));
        $snapshot = $this->journal->inspect($request->reference, $request->context, $request->actor, $reason);
        if ($snapshot->reference->key() !== $request->reference->key()
            || $snapshot->context->value !== $request->context->value
            || $snapshot->currentVersion !== $version) {
            throw new InvalidArgumentException('Object storage write recovery version is unavailable or stale.');
        }
        $stored = $snapshot->latestVersion;
        if ($stored === null || $stored->number !== $version || $stored->operationId === null
            || $stored->scanState !== ObjectStorageContentScanState::Passed
            || ! in_array($stored->operationState, [ObjectStorageOperationState::Uncertain,
                ObjectStorageOperationState::Unavailable], true)) {
            throw new InvalidArgumentException('Object storage write recovery evidence is unavailable.');
        }
        $put = new ObjectStoragePutRequest(
            $request->reference,
            $snapshot->kind,
            $stored->contentLength,
            $stored->sha256,
            $stored->formatVersion,
            $stored->encrypted,
            $stored->encryptionKeyReference,
            $stored->operationId,
        );
        $result = $this->adapter->reconcilePut($put);
        // Provider reconciliation can outlive a grant. Revalidate before either
        // exposing the outcome or committing it into the durable metadata journal.
        $this->access->authorize(new ObjectStorageAccessRequest(
            $request->reference, $request->actor, $request->context, 'storage.write.reconcile'));
        if ($result->reference->key() !== $request->reference->key()
            || $result->operationId->value !== $stored->operationId->value) {
            throw new InvalidArgumentException('Object storage write recovery binding mismatch.');
        }
        if ($result->state === ObjectStorageOperationState::Unavailable) {
            return $result;
        }
        $this->journal->reconcileVersion(
            $request->reference, $version, $result, $request->context, $request->actor, $reason,
        );

        return $result;
    }
}
