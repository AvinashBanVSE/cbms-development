<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/** Non-secret observations made by an inspector over the exact supplied bytes. */
final readonly class ObjectStorageContentInspection
{
    public function __construct(
        public ObjectStorageInspectionOutcome $outcome,
        public string $evidenceReference,
        public string $reasonCode,
        public string $actualFileName,
        public string $actualMediaType,
        public int $contentLength,
        public string $sha256,
    ) {
        ObjectStorageFileName::fromString($actualFileName);
        if ($evidenceReference === '' || trim($evidenceReference) !== $evidenceReference
            || strlen($evidenceReference) > 150 || preg_match('/[\x00-\x1F\x7F]/', $evidenceReference) === 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $reasonCode) !== 1
            || $actualMediaType === '' || trim($actualMediaType) !== $actualMediaType
            || mb_strlen($actualMediaType) > 255 || preg_match('/[\x00-\x1F\x7F]/', $actualMediaType) === 1
            || $contentLength < 0 || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
            throw new InvalidArgumentException('Object storage content inspection is unavailable.');
        }
    }
}
