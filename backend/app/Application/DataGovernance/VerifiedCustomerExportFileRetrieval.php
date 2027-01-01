<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageAccessRequest;
use App\Domain\DataGovernance\CustomerExportAvailabilityWindow;
use App\Domain\DataGovernance\CustomerExportFile;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportRequestPlan;
use App\Shared\Identity\CanonicalIdentifier;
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
        CanonicalIdentifier $downloadOperationId,
        CustomerExportDownloadEvidence $evidence,
    ): VerifiedCustomerExportDownloadResult {
        if ($access->purpose !== 'customer_export'
            || ! $availability->allows($manifest, $requestedAt)
            || ! $manifest->correspondsToRequest($request)
            || ! $manifest->isVerified() || ! $manifest->isCompleteForAuthorizedScope()
        ) {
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
        if ($file === null || ! $evidence->passesFor($manifest, $file, $access, $downloadOperationId)) {
            throw new InvalidArgumentException('Customer export download is unavailable.');
        }

        $content = $this->content->read($access, 'customer export file download');
        try {
            $verifiedContent = ArchiveStoredContentVerifier::verify(
                $content,
                $file->objectReferenceForAuthorizedRetrieval(),
                $file->objectVersion,
                $file->contentLength,
                $file->sha256,
            );

            return new VerifiedCustomerExportDownloadResult($verifiedContent, $evidence);
        } catch (InvalidArgumentException $exception) {
            throw new InvalidArgumentException('Customer export file integrity mismatch.', 0, $exception);
        }
    }
}
