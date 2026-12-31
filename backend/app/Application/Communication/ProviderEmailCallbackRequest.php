<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Bounded untrusted callback input; raw body and headers remain in memory only. */
final readonly class ProviderEmailCallbackRequest
{
    /** @param array<string,string> $headers */
    public function __construct(
        public string $connectionReference,
        public int $connectionVersion,
        public string $rawBody,
        public array $headers,
    ) {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]{0,149}$/D', $connectionReference) !== 1
            || $connectionVersion < 1 || $rawBody === '' || strlen($rawBody) > 65_536
            || count($headers) > 50) {
            throw new InvalidArgumentException('Provider Email callback request is unavailable.');
        }
        foreach ($headers as $name => $value) {
            if (! is_string($name) || preg_match('/^[a-z0-9-]{1,100}$/D', $name) !== 1
                || ! is_string($value) || strlen($value) > 8192
                || preg_match('/[\x00-\x08\x0A-\x1F\x7F]/', $value) === 1) {
                throw new InvalidArgumentException('Provider Email callback request is unavailable.');
            }
        }
    }
}
