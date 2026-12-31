<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Storage\ObjectStorageWriteResult;

interface SupportAttachmentStorageWriter
{
    /** May throw ObjectStorageContentValidationFailure before any provider write. */
    public function write(SupportAttachmentUploadRequest $request): ObjectStorageWriteResult;
}
