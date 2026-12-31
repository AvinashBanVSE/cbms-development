<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/** Adapts an inspector only while its current qualification is available. */
final readonly class QualifiedObjectStorageContentScanner implements ObjectStorageContentScanner
{
    public function __construct(
        private ObjectStorageScannerQualificationReader $qualifications,
        private ObjectStorageContentInspector $inspector,
    ) {}

    public function scan(
        ObjectStorageReference $reference,
        ObjectStorageFileName $fileName,
        string $declaredMediaType,
        int $contentLength,
        string $sha256,
        ObjectStoragePutContent $content,
    ): ObjectStorageContentScanResult {
        $qualification = $this->qualifications->current();
        if ($qualification === null || $content->contentLength !== $contentLength
            || ! hash_equals($content->sha256, $sha256)) {
            throw new InvalidArgumentException('Object storage content validation unavailable.');
        }
        $inspection = $this->inspector->inspect($reference, $fileName, $declaredMediaType, $content);
        if ($inspection->contentLength !== $contentLength || ! hash_equals($inspection->sha256, $sha256)) {
            throw new InvalidArgumentException('Object storage inspection does not match the supplied content.');
        }
        $state = match ($inspection->outcome) {
            ObjectStorageInspectionOutcome::Clear => ObjectStorageContentScanState::Passed,
            ObjectStorageInspectionOutcome::Malicious => ObjectStorageContentScanState::Rejected,
            ObjectStorageInspectionOutcome::Unavailable => ObjectStorageContentScanState::Unavailable,
        };

        return ObjectStorageContentScanResult::forRequest(
            $state, $inspection->evidenceReference, $inspection->reasonCode,
            $reference, $fileName, $declaredMediaType, $contentLength, $sha256,
            $qualification->reference, $qualification->version,
            $inspection->actualFileName, $inspection->actualMediaType,
        );
    }
}
