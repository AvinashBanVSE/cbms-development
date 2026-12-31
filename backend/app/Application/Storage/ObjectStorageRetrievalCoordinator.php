<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/**
 * Coordinates the provider-neutral retrieval boundary.
 *
 * Retrieval is admitted only after current access authorization and the
 * adapter's declared capabilities are checked. An uncertain provider result
 * is reconciled once and never treated as a successful read by inference.
 * This coordinator does not expose a route or turn storage availability into
 * authority.
 */
final readonly class ObjectStorageRetrievalCoordinator
{
    public function __construct(
        private ObjectStorageAdapter $adapter,
        private ObjectStorageAccessAuthorizer $access,
        private ObjectStorageCapabilityGuard $capabilities,
        private ?ObjectStorageMetadataRepository $metadata = null,
        private ?ObjectStorageScannerQualificationReader $scannerQualifications = null,
    ) {}

    public function retrieve(ObjectStorageAccessRequest $request): ObjectStorageOperationResult
    {
        $this->access->authorize($request);
        $this->capabilities->require($this->adapter->definition(), [
            ObjectStorageCapability::Retrieve,
            ObjectStorageCapability::Integrity,
            ObjectStorageCapability::OutcomeReconciliation,
        ]);

        $result = $this->adapter->inspect($request->reference);
        $this->assertReference($request, $result);

        if ($result->state === ObjectStorageOperationState::Uncertain) {
            $result = $this->adapter->reconcile($request->reference);
            $this->assertReference($request, $result);
        }

        if ($result->state !== ObjectStorageOperationState::Committed) {
            throw new InvalidArgumentException('Object storage retrieval unavailable.');
        }

        // Provider inspection may take long enough for the caller's authority
        // to be revoked. Revalidate at the response boundary, matching the
        // content retrieval path, before returning any committed result.
        $this->access->authorize($request);

        return $result;
    }

    /** Retrieves only the current committed, scan-passed metadata version and verifies its bytes. */
    public function retrieveContent(ObjectStorageAccessRequest $request, string $reason): ObjectStorageRetrievedContent
    {
        if ($this->metadata === null || ! $this->adapter instanceof ObjectStorageContentReader
            || $reason === '' || trim($reason) !== $reason || mb_strlen($reason) > 500
            || preg_match('/[\x00-\x1F\x7F]/', $reason) === 1) {
            throw new InvalidArgumentException('Object storage content retrieval unavailable.');
        }
        $this->access->authorize($request);
        $this->capabilities->require($this->adapter->definition(), [
            ObjectStorageCapability::Retrieve,
            ObjectStorageCapability::Integrity,
            ObjectStorageCapability::OutcomeReconciliation,
        ]);
        $snapshot = $this->metadata->inspect($request->reference, $request->context, $request->actor, $reason);
        $version = $snapshot->latestVersion;
        if ($snapshot->reference->key() !== $request->reference->key()
            || $snapshot->context->value !== $request->context->value
            || $version === null || $version->number !== $snapshot->currentVersion
            || $version->operationState !== ObjectStorageOperationState::Committed
            || $version->scanState !== ObjectStorageContentScanState::Passed
            || $version->scanEvidenceReference === null
            || $version->scannerReference === null || $version->scannerVersion === null
            || $version->versionReference === null) {
            throw new InvalidArgumentException('Object storage content version is unavailable.');
        }
        $this->assertCurrentScannerQualification($version);

        $result = $this->adapter->readContent($request->reference, $version->versionReference);
        $this->assertContentBinding($request, $version->versionReference, $result);
        if ($result->operation->state === ObjectStorageOperationState::Uncertain) {
            if (is_resource($result->stream)) {
                fclose($result->stream);
            }
            $reconciled = $this->adapter->reconcile($request->reference);
            $this->assertReference($request, $reconciled);
            if ($reconciled->state !== ObjectStorageOperationState::Committed
                || $reconciled->versionReference !== $version->versionReference) {
                throw new InvalidArgumentException('Object storage content retrieval unavailable.');
            }
            $result = $this->adapter->readContent($request->reference, $version->versionReference);
            $this->assertContentBinding($request, $version->versionReference, $result);
        }
        if ($result->operation->state !== ObjectStorageOperationState::Committed
            || ! is_resource($result->stream)) {
            if (is_resource($result->stream)) {
                fclose($result->stream);
            }
            throw new InvalidArgumentException('Object storage content retrieval unavailable.');
        }

        $content = $this->verifiedContent($request->reference, $version, $result->stream);
        try {
            $this->access->authorize($request);
            $current = $this->metadata->inspect($request->reference, $request->context, $request->actor, $reason);
            $currentVersion = $current->latestVersion;
            if ($current->reference->key() !== $request->reference->key()
                || $current->context->value !== $request->context->value
                || $current->currentVersion !== $version->number
                || $currentVersion === null
                || $currentVersion->number !== $version->number
                || $currentVersion->versionReference !== $version->versionReference
                || $currentVersion->fileName?->value !== $version->fileName?->value
                || $currentVersion->contentLength !== $version->contentLength
                || ! hash_equals($currentVersion->sha256, $version->sha256)
                || $currentVersion->formatVersion !== $version->formatVersion
                || $currentVersion->encrypted !== $version->encrypted
                || $currentVersion->encryptionKeyReference !== $version->encryptionKeyReference
                || $currentVersion->scanEvidenceReference !== $version->scanEvidenceReference
                || $currentVersion->scannerReference !== $version->scannerReference
                || $currentVersion->scannerVersion !== $version->scannerVersion
                || $currentVersion->actualFileName?->value !== $version->actualFileName?->value
                || $currentVersion->actualMediaType !== $version->actualMediaType
                || $currentVersion->operationState !== ObjectStorageOperationState::Committed
                || $currentVersion->scanState !== ObjectStorageContentScanState::Passed
                || $currentVersion->scanEvidenceReference === null
                || $currentVersion->scannerReference === null || $currentVersion->scannerVersion === null) {
                throw new InvalidArgumentException('Object storage content version changed during retrieval.');
            }
            $this->assertCurrentScannerQualification($currentVersion);
        } catch (\Throwable $exception) {
            if (is_resource($content->stream)) {
                fclose($content->stream);
            }
            throw $exception;
        }

        return $content;
    }

    private function assertCurrentScannerQualification(ObjectStorageMetadataVersion $version): void
    {
        if ($this->scannerQualifications === null
            || $version->scannerReference === null || $version->scannerVersion === null) {
            throw new InvalidArgumentException('Object storage scanner qualification is unavailable.');
        }
        $qualification = $this->scannerQualifications->current();
        if ($qualification === null || $qualification->reference !== $version->scannerReference
            || $qualification->version !== $version->scannerVersion) {
            throw new InvalidArgumentException('Object storage scanner qualification is stale.');
        }
    }

    private function assertReference(
        ObjectStorageAccessRequest $request,
        ObjectStorageOperationResult $result,
    ): void {
        if ($result->reference->key() !== $request->reference->key()) {
            throw new InvalidArgumentException('Object storage retrieval reference mismatch.');
        }
    }

    private function assertContentBinding(
        ObjectStorageAccessRequest $request,
        string $versionReference,
        ObjectStorageContentReadResult $result,
    ): void {
        if ($result->operation->reference->key() !== $request->reference->key()) {
            if (is_resource($result->stream)) {
                fclose($result->stream);
            }
            throw new InvalidArgumentException('Object storage retrieval reference mismatch.');
        }
        if ($result->operation->state === ObjectStorageOperationState::Committed
            && $result->operation->versionReference !== $versionReference) {
            if (is_resource($result->stream)) {
                fclose($result->stream);
            }
            throw new InvalidArgumentException('Object storage content version mismatch.');
        }
    }

    /** @param resource $source */
    private function verifiedContent(
        ObjectStorageReference $reference,
        ObjectStorageMetadataVersion $version,
        mixed $source,
    ): ObjectStorageRetrievedContent {
        $output = fopen('php://temp', 'w+b');
        if (! is_resource($output)) {
            fclose($source);
            throw new InvalidArgumentException('Object storage content stream is unavailable.');
        }
        $hash = hash_init('sha256');
        $length = 0;
        try {
            while (! feof($source)) {
                $chunk = fread($source, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($source))) {
                    throw new InvalidArgumentException('Object storage content stream is unavailable.');
                }
                if ($chunk === '') {
                    break;
                }
                $chunkLength = strlen($chunk);
                if ($chunkLength > $version->contentLength - $length) {
                    throw new InvalidArgumentException('Object storage content integrity check failed.');
                }
                $length += $chunkLength;
                hash_update($hash, $chunk);
                if (fwrite($output, $chunk) !== $chunkLength) {
                    throw new InvalidArgumentException('Object storage content stream is unavailable.');
                }
            }
            $digest = hash_final($hash);
        } catch (\Throwable $exception) {
            fclose($source);
            fclose($output);
            throw $exception;
        }
        fclose($source);
        if ($length !== $version->contentLength || ! hash_equals($version->sha256, $digest)
            || fseek($output, 0) !== 0) {
            fclose($output);
            throw new InvalidArgumentException('Object storage content integrity check failed.');
        }

        return new ObjectStorageRetrievedContent($output, $reference, $version->number,
            $version->versionReference ?? throw new InvalidArgumentException('Object storage version is unavailable.'),
            $length, $digest);
    }
}
