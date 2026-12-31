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
        if ($declaredMediaType === '' || trim($declaredMediaType) !== $declaredMediaType
            || mb_strlen($declaredMediaType) > 255 || preg_match('/[\x00-\x1F\x7F]/', $declaredMediaType) === 1) {
            throw new InvalidArgumentException('Object storage media type unavailable.');
        }
        $qualification = $this->qualifications->current();
        if ($qualification === null || $content->contentLength !== $contentLength
            || ! hash_equals($content->sha256, $sha256)) {
            throw new InvalidArgumentException('Object storage content validation unavailable.');
        }
        $inspection = $this->inspector->inspect($reference, $fileName, $declaredMediaType, $content);
        if ($inspection->contentLength !== $contentLength || ! hash_equals($inspection->sha256, $sha256)) {
            throw new InvalidArgumentException('Object storage inspection does not match the supplied content.');
        }
        $current = $this->qualifications->current();
        if ($current === null || $current->reference !== $qualification->reference
            || $current->version !== $qualification->version) {
            throw new InvalidArgumentException('Object storage scanner qualification changed during inspection.');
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
