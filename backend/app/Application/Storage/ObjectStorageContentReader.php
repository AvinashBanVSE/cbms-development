<?php

declare(strict_types=1);

namespace App\Application\Storage;

/** Reads one exact immutable version after the owning access boundary admits it. */
interface ObjectStorageContentReader
{
    public function readContent(ObjectStorageReference $reference, string $versionReference): ObjectStorageContentReadResult;
}
