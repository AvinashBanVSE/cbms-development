<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Application\Storage\ObjectStorageReference;
use App\Application\Storage\ObjectStorageRetrievedContent;
use InvalidArgumentException;
use Throwable;

/** Copies and verifies one exact stored object version before content can be disclosed or certified. */
final class ArchiveStoredContentVerifier
{
    public static function verify(
        ObjectStorageRetrievedContent $content,
        ObjectStorageReference $expectedReference,
        int $expectedVersion,
        int $expectedLength,
        string $expectedSha256,
    ): ObjectStorageRetrievedContent {
        if (! is_resource($content->stream)
            || $content->reference->key() !== $expectedReference->key()
            || $content->version !== $expectedVersion
            || $content->contentLength !== $expectedLength) {
            self::closeSource($content);
            throw new InvalidArgumentException('Stored object content does not match its manifest.');
        }

        $verifiedStream = fopen('php://temp', 'w+b');
        if (! is_resource($verifiedStream)) {
            self::closeSource($content);
            throw new InvalidArgumentException('Stored object content does not match its manifest.');
        }

        $hash = hash_init('sha256');
        $length = 0;
        try {
            while (! feof($content->stream)) {
                $chunk = fread($content->stream, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($content->stream))) {
                    throw new InvalidArgumentException('Stored object content does not match its manifest.');
                }
                if ($chunk === '') {
                    break;
                }
                $chunkLength = strlen($chunk);
                if ($chunkLength > $expectedLength - $length
                    || fwrite($verifiedStream, $chunk) !== $chunkLength) {
                    throw new InvalidArgumentException('Stored object content does not match its manifest.');
                }
                $length += $chunkLength;
                hash_update($hash, $chunk);
            }
            $actualSha256 = hash_final($hash);
        } catch (Throwable $exception) {
            self::closeSource($content);
            fclose($verifiedStream);
            throw new InvalidArgumentException('Stored object content does not match its manifest.', 0, $exception);
        }

        self::closeSource($content);
        if ($length !== $expectedLength || ! hash_equals($expectedSha256, $actualSha256)
            || ! hash_equals($expectedSha256, $content->sha256) || fseek($verifiedStream, 0) !== 0) {
            fclose($verifiedStream);
            throw new InvalidArgumentException('Stored object content does not match its manifest.');
        }

        return new ObjectStorageRetrievedContent(
            $verifiedStream,
            $content->reference,
            $content->version,
            $content->versionReference,
            $length,
            $actualSha256,
        );
    }

    private static function closeSource(ObjectStorageRetrievedContent $content): void
    {
        if (is_resource($content->stream)) {
            fclose($content->stream);
        }
    }
}
