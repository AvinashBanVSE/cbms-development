<?php

declare(strict_types=1);

namespace App\Application\Storage;

interface ObjectStorageContentInspector
{
    public function inspect(
        ObjectStorageReference $reference,
        ObjectStorageFileName $requestedFileName,
        string $declaredMediaType,
        ObjectStoragePutContent $content,
    ): ObjectStorageContentInspection;
}
