<?php

declare(strict_types=1);

namespace App\Application\Storage;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use RuntimeException;

/** Opt-in local adapter with atomic immutable versions; encryption and retention are not claimed. */
final class LocalFilesystemObjectStorageAdapter implements ObjectStorageAdapter, ObjectStorageContentReader, ObjectStoragePutReconciler
{
    private readonly string $root;

    private readonly ObjectStorageAdapterDefinition $definition;

    public function __construct(string $root)
    {
        $resolved = realpath($root);
        if ($resolved === false || ! is_dir($resolved) || is_link($root)) {
            throw new InvalidArgumentException('Local object storage root is unavailable.');
        }
        $this->root = $resolved === DIRECTORY_SEPARATOR ? DIRECTORY_SEPARATOR : rtrim($resolved, DIRECTORY_SEPARATOR);
        $this->definition = new ObjectStorageAdapterDefinition('storage.local_filesystem', 1, [
            ObjectStorageCapability::Create,
            ObjectStorageCapability::Retrieve,
            ObjectStorageCapability::VersionIdentification,
            ObjectStorageCapability::Integrity,
            ObjectStorageCapability::OutcomeReconciliation,
        ]);
    }

    public function definition(): ObjectStorageAdapterDefinition
    {
        return $this->definition;
    }

    public function put(ObjectStoragePutRequest $request, ObjectStoragePutContent $content): ObjectStorageOperationResult
    {
        if ($request->encrypted || $request->kind === ObjectStorageObjectKind::Archive) {
            throw new InvalidArgumentException('Local object storage operation is unsupported.');
        }
        if ($request->contentLength !== $content->contentLength
            || ! hash_equals($request->sha256, $content->sha256)) {
            throw new InvalidArgumentException('Object storage content metadata mismatch.');
        }
        $directory = $this->ensureDirectory($request->reference);
        $lock = $this->lock($directory, LOCK_EX);
        $temporary = null;
        try {
            $fingerprint = $this->requestFingerprint($request);
            $operationPath = $this->operationPath($directory, $request->operationId->value);
            $record = $this->readOperationRecord($operationPath);
            if ($record !== null) {
                if (! hash_equals($record['fingerprint'], $fingerprint)) {
                    throw new InvalidArgumentException('Object storage operation identity conflicts with request.');
                }
                if ($record['state'] === 'committed') {
                    $recordedVersion = $record['version'];
                    $recordedPath = $this->versionPath($directory, $recordedVersion);
                    $this->assertFileIntegrity($recordedPath, $request->contentLength, $request->sha256);

                    return new ObjectStorageOperationResult(
                        ObjectStorageOperationState::Committed,
                        $request->reference,
                        $request->operationId,
                        $recordedVersion,
                        'sha256:'.$request->sha256,
                    );
                }
            } else {
                $this->writeOperationRecord($directory, $request->operationId->value, $fingerprint, 'pending');
            }
            $version = 'sha256:'.$request->sha256;
            $contentPath = $this->versionPath($directory, $version);
            if (is_link($contentPath)) {
                throw new RuntimeException('Local object storage content path is unavailable.');
            }
            if (is_file($contentPath)) {
                $this->assertFileIntegrity($contentPath, $request->contentLength, $request->sha256);
            } else {
                $temporary = tempnam($directory, '.write-');
                if ($temporary === false || realpath(dirname($temporary)) !== realpath($directory)) {
                    if (is_string($temporary) && is_file($temporary)) {
                        unlink($temporary);
                    }
                    throw new RuntimeException('Local object storage write is unavailable.');
                }
                $this->copyVerifiedContent($content, $temporary, $request->contentLength, $request->sha256);
                if (! chmod($temporary, 0600) || ! rename($temporary, $contentPath)) {
                    throw new RuntimeException('Local object storage commit is unavailable.');
                }
                $temporary = null;
            }
            $this->writeCurrentVersion($directory, $version);
            $this->writeOperationRecord($directory, $request->operationId->value, $fingerprint, 'committed', $version);

            return new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed,
                $request->reference,
                $request->operationId,
                $version,
                'sha256:'.$request->sha256,
            );
        } finally {
            if ($temporary !== null && is_file($temporary)) {
                unlink($temporary);
            }
            $this->unlock($lock);
        }
    }

    public function inspect(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        $directory = $this->objectDirectory($reference);
        if (! is_dir($directory)) {
            return $this->notFound($reference);
        }
        $this->assertObjectDirectory($reference);
        $lock = $this->lock($directory, LOCK_SH);
        try {
            $version = $this->currentVersion($directory);
            if ($version === null) {
                return $this->notFound($reference);
            }
            $path = $this->versionPath($directory, $version);
            $digest = substr($version, strlen('sha256:'));
            if (! is_file($path)) {
                return new ObjectStorageOperationResult(ObjectStorageOperationState::Uncertain,
                    $reference, CanonicalIdentifier::generate(), $version);
            }
            if (is_link($path)) {
                throw new RuntimeException('Local object storage content path is unavailable.');
            }
            $this->assertFileIntegrity($path, filesize($path) ?: 0, $digest);

            return new ObjectStorageOperationResult(ObjectStorageOperationState::Committed,
                $reference, CanonicalIdentifier::generate(), $version, $version);
        } finally {
            $this->unlock($lock);
        }
    }

    public function reconcile(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        return $this->inspect($reference);
    }

    public function reconcilePut(ObjectStoragePutRequest $request): ObjectStorageOperationResult
    {
        $directory = $this->objectDirectory($request->reference);
        if (! is_dir($directory)) {
            return new ObjectStorageOperationResult(
                ObjectStorageOperationState::NotFound,
                $request->reference,
                $request->operationId,
            );
        }
        $this->assertObjectDirectory($request->reference);
        $lock = $this->lock($directory, LOCK_SH);
        try {
            $version = 'sha256:'.$request->sha256;
            $operationPath = $this->operationPath($directory, $request->operationId->value);
            $record = $this->readOperationRecord($operationPath);
            if ($record !== null) {
                if (! hash_equals($record['fingerprint'], $this->requestFingerprint($request))) {
                    throw new InvalidArgumentException('Object storage operation identity conflicts with request.');
                }
                if ($record['state'] === 'committed') {
                    if ($record['version'] !== $version) {
                        throw new InvalidArgumentException('Object storage operation identity conflicts with request.');
                    }
                    $this->assertFileIntegrity($this->versionPath($directory, $record['version']), $request->contentLength, $request->sha256);

                    return new ObjectStorageOperationResult(
                        ObjectStorageOperationState::Committed,
                        $request->reference,
                        $request->operationId,
                        $version,
                        $version,
                    );
                }
                if ($this->currentVersion($directory) === $version) {
                    $this->assertFileIntegrity($this->versionPath($directory, $version), $request->contentLength, $request->sha256);

                    return new ObjectStorageOperationResult(
                        ObjectStorageOperationState::Committed,
                        $request->reference,
                        $request->operationId,
                        $version,
                        $version,
                    );
                }
            }
            $path = $this->versionPath($directory, $version);
            if (! is_file($path) || is_link($path)) {
                return new ObjectStorageOperationResult(
                    ObjectStorageOperationState::Uncertain,
                    $request->reference,
                    $request->operationId,
                    $version,
                );
            }
            $this->assertFileIntegrity($path, $request->contentLength, $request->sha256);
            if ($this->currentVersion($directory) !== $version) {
                return new ObjectStorageOperationResult(
                    ObjectStorageOperationState::Uncertain,
                    $request->reference,
                    $request->operationId,
                    $version,
                );
            }

            return new ObjectStorageOperationResult(
                ObjectStorageOperationState::Committed,
                $request->reference,
                $request->operationId,
                $version,
                $version,
            );
        } finally {
            $this->unlock($lock);
        }
    }

    public function remove(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        return new ObjectStorageOperationResult(ObjectStorageOperationState::Rejected,
            $reference, CanonicalIdentifier::generate());
    }

    public function readContent(ObjectStorageReference $reference, string $versionReference): ObjectStorageContentReadResult
    {
        if (preg_match('/^sha256:[a-f0-9]{64}$/D', $versionReference) !== 1) {
            return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
                ObjectStorageOperationState::Rejected, $reference, CanonicalIdentifier::generate(), $versionReference,
            ), null);
        }
        $directory = $this->objectDirectory($reference);
        if (! is_dir($directory)) {
            return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
                ObjectStorageOperationState::NotFound, $reference, CanonicalIdentifier::generate(), $versionReference,
            ), null);
        }
        $this->assertObjectDirectory($reference);
        $path = $this->versionPath($directory, $versionReference);
        if (is_link($path)) {
            return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
                ObjectStorageOperationState::Rejected, $reference, CanonicalIdentifier::generate(), $versionReference,
            ), null);
        }
        if (! is_file($path)) {
            return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
                ObjectStorageOperationState::NotFound, $reference, CanonicalIdentifier::generate(), $versionReference,
            ), null);
        }
        $digest = substr($versionReference, strlen('sha256:'));
        $length = filesize($path);
        if ($length === false) {
            return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
                ObjectStorageOperationState::Uncertain, $reference, CanonicalIdentifier::generate(), $versionReference,
            ), null);
        }
        $this->assertFileIntegrity($path, $length, $digest);
        $stream = fopen($path, 'rb');
        if (! is_resource($stream)) {
            return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
                ObjectStorageOperationState::Uncertain, $reference, CanonicalIdentifier::generate(), $versionReference,
            ), null);
        }

        return new ObjectStorageContentReadResult(new ObjectStorageOperationResult(
            ObjectStorageOperationState::Committed, $reference, CanonicalIdentifier::generate(), $versionReference,
            $versionReference,
        ), $stream);
    }

    private function objectDirectory(ObjectStorageReference $reference): string
    {
        return $this->scopeDirectory($reference).DIRECTORY_SEPARATOR.hash('sha256', $reference->stableId);
    }

    private function scopeDirectory(ObjectStorageReference $reference): string
    {
        return $this->root.DIRECTORY_SEPARATOR.hash('sha256', $reference->scope);
    }

    private function versionPath(string $directory, string $version): string
    {
        $digest = str_starts_with($version, 'sha256:') ? substr($version, 7) : '';
        if (preg_match('/^[a-f0-9]{64}$/D', $digest) !== 1) {
            throw new InvalidArgumentException('Local object storage version is unavailable.');
        }

        return $directory.DIRECTORY_SEPARATOR.$digest.'.blob';
    }

    private function operationPath(string $directory, string $operationId): string
    {
        return $directory.DIRECTORY_SEPARATOR.'.operation-'.$operationId;
    }

    private function requestFingerprint(ObjectStoragePutRequest $request): string
    {
        return hash('sha256', implode("\0", [
            $request->reference->scope,
            $request->reference->stableId,
            $request->kind->value,
            (string) $request->contentLength,
            $request->sha256,
            $request->formatVersion,
            $request->encrypted ? '1' : '0',
            $request->encryptionKeyReference ?? '',
        ]));
    }

    /** @return array{fingerprint:string,state:string,version:string}|null */
    private function readOperationRecord(string $path): ?array
    {
        if (is_link($path)) {
            throw new RuntimeException('Local object storage operation record is unavailable.');
        }
        if (! is_file($path)) {
            return null;
        }
        $record = file_get_contents($path);
        if (! is_string($record)) {
            throw new RuntimeException('Local object storage operation record is unavailable.');
        }
        if (preg_match('/^([a-f0-9]{64})\npending\n$/D', $record, $matches) === 1) {
            return ['fingerprint' => $matches[1], 'state' => 'pending', 'version' => ''];
        }
        if (preg_match('/^([a-f0-9]{64})\ncommitted\n(sha256:[a-f0-9]{64})\n$/D', $record, $matches) === 1) {
            return ['fingerprint' => $matches[1], 'state' => 'committed', 'version' => $matches[2]];
        }

        throw new RuntimeException('Local object storage operation record is unavailable.');
    }

    private function writeOperationRecord(
        string $directory,
        string $operationId,
        string $fingerprint,
        string $state,
        ?string $version = null,
    ): void {
        $path = $this->operationPath($directory, $operationId);
        if (is_link($path) || ! in_array($state, ['pending', 'committed'], true)
            || ($state === 'committed' && $version === null)
            || ($state === 'pending' && $version !== null)) {
            throw new RuntimeException('Local object storage operation record is unavailable.');
        }
        $temporary = tempnam($directory, '.operation-');
        if ($temporary === false || realpath(dirname($temporary)) !== realpath($directory)) {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
            throw new RuntimeException('Local object storage operation record is unavailable.');
        }
        try {
            $stream = fopen($temporary, 'wb');
            if (! is_resource($stream)) {
                throw new RuntimeException('Local object storage operation record is unavailable.');
            }
            try {
                $record = $state === 'pending'
                    ? $fingerprint."\npending\n"
                    : $fingerprint."\ncommitted\n".$version."\n";
                if (fwrite($stream, $record) !== strlen($record) || ! fflush($stream) || ! fsync($stream)) {
                    throw new RuntimeException('Local object storage operation record is unavailable.');
                }
            } finally {
                fclose($stream);
            }
            if (! chmod($temporary, 0600) || ! rename($temporary, $path)) {
                throw new RuntimeException('Local object storage operation record is unavailable.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function ensureDirectory(ObjectStorageReference $reference): string
    {
        $scopeDirectory = $this->scopeDirectory($reference);
        if (! is_dir($scopeDirectory) && ! mkdir($scopeDirectory, 0700) && ! is_dir($scopeDirectory)) {
            throw new RuntimeException('Local object storage directory is unavailable.');
        }
        $this->assertDirectory($scopeDirectory);
        $directory = $this->objectDirectory($reference);
        if (! is_dir($directory) && ! mkdir($directory, 0700) && ! is_dir($directory)) {
            throw new RuntimeException('Local object storage directory is unavailable.');
        }
        $this->assertDirectory($directory);

        return $directory;
    }

    private function assertObjectDirectory(ObjectStorageReference $reference): void
    {
        $scopeDirectory = $this->scopeDirectory($reference);
        if (! is_dir($scopeDirectory)) {
            throw new RuntimeException('Local object storage directory is unavailable.');
        }
        $this->assertDirectory($scopeDirectory);
        $this->assertDirectory($this->objectDirectory($reference));
    }

    private function assertDirectory(string $directory): void
    {
        $resolved = realpath($directory);
        $rootPrefix = $this->root === DIRECTORY_SEPARATOR ? DIRECTORY_SEPARATOR : $this->root.DIRECTORY_SEPARATOR;
        if ($resolved === false || is_link($directory)
            || ! str_starts_with($resolved, $rootPrefix)) {
            throw new RuntimeException('Local object storage directory is unavailable.');
        }
    }

    /** @return resource */
    private function lock(string $directory, int $mode): mixed
    {
        $path = $directory.DIRECTORY_SEPARATOR.'.lock';
        if (is_link($path)) {
            throw new RuntimeException('Local object storage lock is unavailable.');
        }
        $stream = fopen($path, 'c+b');
        if (! is_resource($stream) || ! flock($stream, $mode)) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw new RuntimeException('Local object storage lock is unavailable.');
        }
        if (! chmod($path, 0600)) {
            $this->unlock($stream);
            throw new RuntimeException('Local object storage lock is unavailable.');
        }

        return $stream;
    }

    /** @param resource $lock */
    private function unlock(mixed $lock): void
    {
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    private function currentVersion(string $directory): ?string
    {
        $path = $directory.DIRECTORY_SEPARATOR.'.current';
        if (is_link($path)) {
            throw new RuntimeException('Local object storage version index is unavailable.');
        }
        if (! is_file($path)) {
            return null;
        }
        $value = file_get_contents($path);
        if (! is_string($value) || preg_match('/^sha256:[a-f0-9]{64}$/D', $value) !== 1) {
            throw new RuntimeException('Local object storage version index is corrupt.');
        }

        return $value;
    }

    private function writeCurrentVersion(string $directory, string $version): void
    {
        $temporary = tempnam($directory, '.current-');
        if ($temporary === false || realpath(dirname($temporary)) !== realpath($directory)) {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
            throw new RuntimeException('Local object storage version index is unavailable.');
        }
        try {
            $stream = fopen($temporary, 'wb');
            if (! is_resource($stream)) {
                throw new RuntimeException('Local object storage version index is unavailable.');
            }
            try {
                if (fwrite($stream, $version) !== strlen($version) || ! fflush($stream) || ! fsync($stream)) {
                    throw new RuntimeException('Local object storage version index is unavailable.');
                }
            } finally {
                fclose($stream);
            }
            if (! chmod($temporary, 0600) || ! rename($temporary, $directory.DIRECTORY_SEPARATOR.'.current')) {
                throw new RuntimeException('Local object storage version index is unavailable.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function copyVerifiedContent(
        ObjectStoragePutContent $content,
        string $target,
        int $expectedLength,
        string $expectedDigest,
    ): void {
        $source = $content->stream();
        $destination = fopen($target, 'wb');
        if (! is_resource($destination)) {
            fclose($source);
            throw new RuntimeException('Local object storage write is unavailable.');
        }
        $length = 0;
        $hash = hash_init('sha256');
        try {
            while (! feof($source)) {
                $chunk = fread($source, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($source))) {
                    throw new RuntimeException('Local object storage content is unavailable.');
                }
                if ($chunk === '') {
                    break;
                }
                $length += strlen($chunk);
                hash_update($hash, $chunk);
                if (fwrite($destination, $chunk) !== strlen($chunk)) {
                    throw new RuntimeException('Local object storage write is unavailable.');
                }
            }
            if (! fflush($destination) || ! fsync($destination) || $length !== $expectedLength
                || ! hash_equals($expectedDigest, hash_final($hash))) {
                throw new InvalidArgumentException('Object storage content integrity check failed.');
            }
        } finally {
            fclose($source);
            fclose($destination);
        }
    }

    private function assertFileIntegrity(string $path, int $expectedLength, string $expectedDigest): void
    {
        $actualLength = filesize($path);
        $actualDigest = hash_file('sha256', $path);
        if ($actualLength === false || $actualLength !== $expectedLength || $actualDigest === false
            || ! hash_equals($expectedDigest, $actualDigest)) {
            throw new RuntimeException('Local object storage content integrity check failed.');
        }
    }

    private function notFound(ObjectStorageReference $reference): ObjectStorageOperationResult
    {
        return new ObjectStorageOperationResult(ObjectStorageOperationState::NotFound,
            $reference, CanonicalIdentifier::generate());
    }
}
