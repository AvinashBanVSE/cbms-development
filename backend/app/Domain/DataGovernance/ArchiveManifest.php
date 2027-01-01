<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Application\Storage\ObjectStorageLogicalReference;
use App\Application\Storage\ObjectStorageReference;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Immutable archive inventory. A manifest is not verified merely because its
 * objects were uploaded; verification must bind to its exact fingerprint.
 * Implements the manifest identity/inventory and verification boundary in
 * Group 13 13.07.R07, R11, R13-R15, and R26; it does not authorize disposal.
 */
final readonly class ArchiveManifest
{
    /** @param list<mixed> $segments
     * @param  list<mixed>  $preservationReferences
     */
    public function __construct(
        public CanonicalIdentifier $archiveId,
        public CanonicalIdentifier $operationId,
        public string $scope,
        public string $sourceContext,
        public DateTimeImmutable $sourceCutoff,
        public DateTimeImmutable $generatedAt,
        public string $formatVersion,
        public string $adapterVersion,
        public string $encryptionKeyReference,
        public array $segments,
        public array $preservationReferences = [],
        public ?ArchiveManifestVerification $verification = null,
    ) {
        if ($archiveId->value === $operationId->value || $generatedAt < $sourceCutoff
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $scope) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $sourceContext) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,49}$/D', $formatVersion) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,49}$/D', $adapterVersion) !== 1
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $encryptionKeyReference) !== 1
            || ! array_is_list($segments)
            || ! array_is_list($preservationReferences)
            || $segments === []) {
            throw new InvalidArgumentException('Archive manifest unavailable.');
        }

        $ids = [];
        foreach ($segments as $segment) {
            if (! $segment instanceof ArchiveManifestSegment || isset($ids[$segment->segmentId])) {
                throw new InvalidArgumentException('Archive manifest segment inventory unavailable.');
            }
            $ids[$segment->segmentId] = true;
        }
        foreach ($preservationReferences as $reference) {
            if (! is_string($reference) || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1) {
                throw new InvalidArgumentException('Archive manifest preservation reference unavailable.');
            }
        }
        if (count(array_unique($preservationReferences)) !== count($preservationReferences)) {
            throw new InvalidArgumentException('Archive manifest preservation reference unavailable.');
        }
        if ($verification !== null && ($verification->verifiedAt < $this->generatedAt
            || ! $verification->passedFor($this->fingerprint()))) {
            throw new InvalidArgumentException('Archive manifest verification is not bound to a passing inventory.');
        }
    }

    public function fingerprint(): string
    {
        $segments = [];
        foreach ($this->segments as $segment) {
            if (! $segment instanceof ArchiveManifestSegment) {
                throw new InvalidArgumentException('Archive manifest segment inventory unavailable.');
            }
            $segments[] = [
                $segment->segmentId,
                $segment->storageObjectReference->key(),
                $segment->storageObjectVersion,
                $segment->recordSet,
                $segment->schemaVersion,
                $segment->recordCount,
                $segment->contentLength,
                $segment->sha256,
                $segment->logicalReference->key(),
                $segment->dependencyReferences,
            ];
        }

        return hash('sha256', json_encode([
            $this->archiveId->value,
            $this->operationId->value,
            $this->scope,
            $this->sourceContext,
            $this->sourceCutoff->format('Y-m-d\TH:i:s.uP'),
            $this->generatedAt->format('Y-m-d\TH:i:s.uP'),
            $this->formatVersion,
            $this->adapterVersion,
            $this->encryptionKeyReference,
            $segments,
            $this->preservationReferences,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function withVerification(ArchiveManifestVerification $verification): self
    {
        if (! $verification->passedFor($this->fingerprint())) {
            throw new InvalidArgumentException('Archive manifest verification did not pass.');
        }

        return new self(
            $this->archiveId,
            $this->operationId,
            $this->scope,
            $this->sourceContext,
            $this->sourceCutoff,
            $this->generatedAt,
            $this->formatVersion,
            $this->adapterVersion,
            $this->encryptionKeyReference,
            $this->segments,
            $this->preservationReferences,
            $verification,
        );
    }

    public function segment(string $segmentId): ArchiveManifestSegment
    {
        foreach ($this->segments as $segment) {
            if ($segment instanceof ArchiveManifestSegment && $segment->segmentId === $segmentId) {
                return $segment;
            }
        }

        throw new InvalidArgumentException('Archive manifest segment unavailable.');
    }

    public function containsStorageObject(ObjectStorageReference $reference): bool
    {
        foreach ($this->segments as $segment) {
            if ($segment instanceof ArchiveManifestSegment
                && $segment->storageObjectReference->key() === $reference->key()) {
                return true;
            }
        }

        return false;
    }

    public function containsStorageObjectVersion(ObjectStorageReference $reference, int $version): bool
    {
        if ($version < 1) {
            return false;
        }
        foreach ($this->segments as $segment) {
            if ($segment instanceof ArchiveManifestSegment
                && $segment->storageObjectReference->key() === $reference->key()
                && $segment->storageObjectVersion === $version) {
                return true;
            }
        }

        return false;
    }

    public function containsLogicalReference(ObjectStorageLogicalReference $reference): bool
    {
        foreach ($this->segments as $segment) {
            if ($segment instanceof ArchiveManifestSegment && $segment->logicalReference->key() === $reference->key()) {
                return true;
            }
        }

        return false;
    }

    public function isVerified(): bool
    {
        return $this->verification !== null && $this->verification->passedFor($this->fingerprint());
    }
}
