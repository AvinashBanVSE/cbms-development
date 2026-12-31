<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Storage\ObjectStorageWriteResult;
use App\Application\Storage\ObjectStorageWriteWorkflow;

/** Adapts the generic storage lifecycle to the exact Support upload request. */
final readonly class ObjectStorageSupportAttachmentStorageWriter implements SupportAttachmentStorageWriter
{
    public function __construct(private ObjectStorageWriteWorkflow $storage) {}

    public function write(SupportAttachmentUploadRequest $request): ObjectStorageWriteResult
    {
        return $this->storage->write(
            $request->storageAccess, $request->storagePut, $request->content,
            $request->fileName, $request->declaredMediaType, $request->reason,
        );
    }
}
