<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Application\Storage\ObjectStorageRetrievedContent;
use App\Domain\DataGovernance\CustomerExportAvailabilityWindow;
use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportRequestPlan;
use DateTimeImmutable;
use InvalidArgumentException;

/** Current-authority, exact-version file download; never exposes a provider link. */
final readonly class VerifiedCustomerExportFileRetrieval
{
    public function __construct(private ArchiveSegmentContentReader $content) {}

    public function retrieve(
        CustomerExportManifest $manifest,
        CustomerExportAvailabilityWindow $availability,
        DateTimeImmutable $requestedAt,
        CustomerExportRequestPlan $request,
        string $fileId,
        ObjectStorageAccessRequest $access,
        CustomerExportDownloadEvidence $evidence,
    ): ObjectStorageRetrievedContent {
        if ($access->purpose !== 'customer_export'
            || ! $availability->allows($manifest, $requestedAt)
            || ! $manifest->correspondsToRequest($request)
            || ! $manifest->isVerified() || ! $manifest->isCompleteForAuthorizedScope()
            || ! $evidence->passesFor($manifest, $access)) {
            throw new InvalidArgumentException('Customer export download is unavailable.');
        }

        $file = null;
        foreach ($manifest->files as $candidate) {
            if (! $candidate instanceof CustomerExportFile) {
                throw new InvalidArgumentException('Customer export download is unavailable.');
            }
            if ($candidate->fileId === $fileId) {
                $file = $candidate;
                break;
            }
        }
        if ($file === null || $access->reference->key() !== $file->objectReferenceForAuthorizedRetrieval()->key()) {
            throw new InvalidArgumentException('Customer export download is unavailable.');
        }

        $content = $this->content->read($access, 'customer export file download');
        if ($content->reference->key() !== $file->objectReferenceForAuthorizedRetrieval()->key()
            || $content->version !== $file->objectVersion
            || $content->contentLength !== $file->contentLength
            || ! hash_equals($file->sha256, $content->sha256)) {
            if (is_resource($content->stream)) {
                fclose($content->stream);
            }
            throw new InvalidArgumentException('Customer export file integrity mismatch.');
        }

        return $content;
    }
}
