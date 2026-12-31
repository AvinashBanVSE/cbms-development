<?php

declare(strict_types=1);

namespace App\Application\Storage;

/** Connects an authorized, scanned provider write to durable version metadata. */
final readonly class ObjectStorageWriteWorkflow
{
    public function __construct(
        private ObjectStoragePutCoordinator $puts,
        private ObjectStorageMetadataRepository $metadata,
    ) {}

    public function write(
        ObjectStorageAccessRequest $access,
        ObjectStoragePutRequest $request,
        ObjectStoragePutContent $content,
        ObjectStorageFileName $fileName,
        string $declaredMediaType,
        string $reason,
    ): ObjectStorageWriteResult {
        if ($access->reference->key() !== $request->reference->key()) {
            throw new \InvalidArgumentException('Object storage write reference mismatch.');
        }
        if ($reason === '' || $reason !== trim($reason) || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new \InvalidArgumentException('Object storage operation reason unavailable.');
        }
        $version = null;
        $alreadyCommitted = false;
        $execution = $this->puts->execute(
            $access, $request, $content, $fileName, $declaredMediaType,
            function (ObjectStorageOperationResult $pending, ObjectStorageContentScanResult $scan) use (
                $request, $fileName, $declaredMediaType, $access, $reason, &$version, &$alreadyCommitted,
            ): ?ObjectStorageOperationResult {
                if ($pending->state !== ObjectStorageOperationState::Uncertain
                    || $pending->reference->key() !== $request->reference->key()
                    || $pending->operationId->value !== $request->operationId->value) {
                    throw new \InvalidArgumentException('Object storage write reservation binding unavailable.');
                }
                $snapshot = $this->metadata->inspect(
                    $request->reference, $access->context, $access->actor, $reason,
                );
                if ($snapshot->reference->key() !== $request->reference->key()
                    || $snapshot->context->value !== $access->context->value
                    || $snapshot->kind !== $request->kind) {
                    throw new \InvalidArgumentException('Object storage write metadata binding unavailable.');
                }
                $existing = $snapshot->latestVersion;
                if ($existing !== null && $existing->operationId?->value === $request->operationId->value) {
                    if ($existing->fileName?->value !== $fileName->value
                        || $existing->contentLength !== $request->contentLength
                        || $existing->sha256 !== $request->sha256
                        || $existing->formatVersion !== $request->formatVersion
                        || $existing->encrypted !== $request->encrypted
                        || $existing->encryptionKeyReference !== $request->encryptionKeyReference) {
                        throw new \InvalidArgumentException('Object storage operation identity conflicts with persisted evidence.');
                    }
                    if ($existing->operationState === ObjectStorageOperationState::Committed) {
                        $version = $existing->number;
                        $alreadyCommitted = true;

                        return new ObjectStorageOperationResult(
                            ObjectStorageOperationState::Committed, $request->reference,
                            $request->operationId, $existing->versionReference, $existing->evidenceReference,
                        );
                    }
                    if (! in_array($existing->operationState, [ObjectStorageOperationState::Uncertain,
                        ObjectStorageOperationState::Unavailable], true)) {
                        throw new \InvalidArgumentException('Object storage write operation is already terminal.');
                    }
                    return new ObjectStorageOperationResult(
                        ObjectStorageOperationState::Uncertain, $request->reference, $request->operationId,
                    );
                }
                $version = $this->writeJournal()->reserveUncertainVersion(
                    $request->reference, $request, $scan, $fileName, $declaredMediaType,
                    $access->context, $access->actor, $reason,
                );

                return null;
            },
        );
        if ($version === null) {
            throw new \InvalidArgumentException('Object storage write reservation unavailable.');
        }
        if (! $alreadyCommitted) {
            $this->metadata->reconcileVersion(
                $request->reference, $version, $execution->operation,
                $access->context, $access->actor, $reason,
            );
        }

        return new ObjectStorageWriteResult($execution->operation, $execution->scan, $version);
    }

    private function writeJournal(): ObjectStorageWriteJournal
    {
        if (! ($this->metadata instanceof ObjectStorageWriteJournal)) {
            throw new \InvalidArgumentException('Object storage write journal unavailable.');
        }

        return $this->metadata;
    }
}
