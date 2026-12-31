<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/** Non-secret scanner outcome; raw content and scanner payloads are excluded. */
final readonly class ObjectStorageContentScanResult
{
    public function __construct(
        public ObjectStorageContentScanState $state,
        public string $evidenceReference,
        public string $reasonCode,
        public ?string $requestFingerprint = null,
        public ?string $scannerReference = null,
        public ?string $scannerVersion = null,
        public ?string $actualFileName = null,
        public ?string $actualMediaType = null,
    ) {
        if ($actualFileName !== null) {
            ObjectStorageFileName::fromString($actualFileName);
        }
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $evidenceReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $reasonCode) !== 1
            || ($requestFingerprint !== null && preg_match('/^[a-f0-9]{64}$/D', $requestFingerprint) !== 1)
            || ($scannerReference !== null && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $scannerReference) !== 1)
            || ($scannerVersion !== null && preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,79}$/D', $scannerVersion) !== 1)
            || (($scannerReference === null) !== ($scannerVersion === null))
            || ($state === ObjectStorageContentScanState::Passed
                && ($scannerReference === null || $scannerVersion === null))
            || ($actualMediaType !== null && ($actualMediaType === '' || trim($actualMediaType) !== $actualMediaType
                || mb_strlen($actualMediaType) > 255 || preg_match('/[\\x00-\\x1F\\x7F]/', $actualMediaType) === 1))) {
            throw new InvalidArgumentException('Object storage scan result unavailable.');
        }
    }

    public static function forRequest(
        ObjectStorageContentScanState $state,
        string $evidenceReference,
        string $reasonCode,
        ObjectStorageReference $reference,
        ?ObjectStorageFileName $fileName,
        string $declaredMediaType,
        int $contentLength,
        string $sha256,
        ?string $scannerReference = null,
        ?string $scannerVersion = null,
        ?string $actualFileName = null,
        ?string $actualMediaType = null,
    ): self {
        return new self($state, $evidenceReference, $reasonCode,
            self::fingerprint($reference, $fileName, $declaredMediaType, $contentLength, $sha256),
            $scannerReference, $scannerVersion, $actualFileName, $actualMediaType);
    }

    public function matchesRequest(
        ObjectStorageReference $reference,
        ?ObjectStorageFileName $fileName,
        string $declaredMediaType,
        int $contentLength,
        string $sha256,
    ): bool {
        return $this->requestFingerprint !== null && hash_equals(
            $this->requestFingerprint,
            self::fingerprint($reference, $fileName, $declaredMediaType, $contentLength, $sha256),
        );
    }

    private static function fingerprint(
        ObjectStorageReference $reference,
        ?ObjectStorageFileName $fileName,
        string $declaredMediaType,
        int $contentLength,
        string $sha256,
    ): string {
        if ($declaredMediaType === '' || trim($declaredMediaType) !== $declaredMediaType
            || preg_match('/[\x00-\x1F\x7F]/', $declaredMediaType) === 1
            || mb_strlen($declaredMediaType) > 255
            || $contentLength < 0 || preg_match('/^[a-f0-9]{64}$/D', $sha256) !== 1) {
            throw new InvalidArgumentException('Object storage scan request unavailable.');
        }

        return hash('sha256', implode("\0", [
            $reference->key(), $fileName?->value ?? '', $declaredMediaType, (string) $contentLength, $sha256,
        ]));
    }
}
