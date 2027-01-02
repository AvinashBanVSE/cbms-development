<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageReference;
use InvalidArgumentException;

/** Immutable, non-secret inventory for one independently addressable archive segment. */
final readonly class ArchiveManifestSegment
{
    /** @var list<string> */
    public array $dependencyReferences;

    /** @param array<array-key, mixed> $dependencyReferences */
    public function __construct(
        public string $segmentId,
        public ObjectStorageReference $storageObjectReference,
        public int $storageObjectVersion,
        public string $recordSet,
        public string $schemaVersion,
        public int $recordCount,
        public int $contentLength,
        public string $sha256,
        public ObjectStorageLogicalReference $logicalReference,
        array $dependencyReferences = [],
    ) {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $segmentId) !== 1
            || $storageObjectVersion < 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $recordSet) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,49}$/D', $schemaVersion) !== 1
            || $recordCount < 0 || $contentLength < 0
            || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
            throw new InvalidArgumentException('Archive manifest segment unavailable.');
        }

        if (! array_is_list($dependencyReferences)) {
            throw new InvalidArgumentException('Archive manifest dependency unavailable.');
        }
        foreach ($dependencyReferences as $reference) {
            if (! is_string($reference) || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Archive manifest dependency unavailable.');
            }
        }
        if (count(array_unique($dependencyReferences)) !== count($dependencyReferences)) {
            throw new InvalidArgumentException('Archive manifest dependency unavailable.');
        }
        $this->dependencyReferences = $dependencyReferences;
    }
}
