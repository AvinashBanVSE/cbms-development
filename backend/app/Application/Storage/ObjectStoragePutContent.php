<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/** Rewindable private spool of the exact bytes admitted for scanning and storage. */
final class ObjectStoragePutContent
{
    /** @var resource */
    private $stream;

    private function __construct(mixed $stream, public readonly int $contentLength, public readonly string $sha256)
    {
        $this->stream = $stream;
    }

    /** @param resource $source */
    public static function fromStream(mixed $source): self
    {
        if (! is_resource($source) || get_resource_type($source) !== 'stream') {
            throw new InvalidArgumentException('Object storage content stream is unavailable.');
        }
        $spool = tmpfile();
        if (! is_resource($spool)) {
            throw new InvalidArgumentException('Object storage content spool is unavailable.');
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
                $length += strlen($chunk);
                hash_update($hash, $chunk);
                if (fwrite($spool, $chunk) !== strlen($chunk)) {
                    throw new InvalidArgumentException('Object storage content spool is unavailable.');
                }
            }
            $digest = hash_final($hash);
            if (! fflush($spool)) {
                throw new InvalidArgumentException('Object storage content spool is unavailable.');
            }

            return new self($spool, $length, $digest);
        } catch (\Throwable $exception) {
            fclose($spool);
            throw $exception;
        }
    }

    public static function fromBytes(string $bytes): self
    {
        $source = fopen('php://temp', 'w+b');
        if (! is_resource($source) || fwrite($source, $bytes) !== strlen($bytes) || fseek($source, 0) !== 0) {
            if (is_resource($source)) {
                fclose($source);
            }
            throw new InvalidArgumentException('Object storage content stream is unavailable.');
        }
        try {
            return self::fromStream($source);
        } finally {
            fclose($source);
        }
    }

    /** @return resource A new independent read-only stream; the caller must close it. */
    public function stream(): mixed
    {
        if (! is_resource($this->stream)) {
            throw new InvalidArgumentException('Object storage content stream is unavailable.');
        }
        $metadata = stream_get_meta_data($this->stream);
        $uri = $metadata['uri'] ?? null;
        $reader = is_string($uri) ? fopen($uri, 'rb') : false;
        if (! is_resource($reader)) {
            throw new InvalidArgumentException('Object storage content stream is unavailable.');
        }

        return $reader;
    }

    public function __destruct()
    {
        if (is_resource($this->stream)) {
            fclose($this->stream);
        }
    }
}
