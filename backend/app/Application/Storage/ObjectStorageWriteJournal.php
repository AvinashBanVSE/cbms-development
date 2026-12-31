<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;

/** Durable journal for scanned provider writes, including unresolved outcomes that require recovery. */
interface ObjectStorageWriteJournal extends ObjectStorageMetadataRepository
{
    public function reserveUncertainVersion(
        ObjectStorageReference $reference,
        ObjectStoragePutRequest $request,
        ObjectStorageContentScanResult $scan,
        ?ObjectStorageFileName $fileName,
        string $declaredMediaType,
        CanonicalIdentifier $context,
        CanonicalIdentifier $actor,
        string $reason,
    ): int;
}
