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
        $execution = $this->puts->execute($access, $request, $content, $fileName, $declaredMediaType);
        $version = $this->metadata->appendVersion(
            $request->reference,
            $request,
            $execution->operation,
            $execution->scan,
            $fileName,
            $access->context,
            $access->actor,
            $reason,
        );

        return new ObjectStorageWriteResult($execution->operation, $execution->scan, $version);
    }
}
