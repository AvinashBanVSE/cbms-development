<?php

declare(strict_types=1);

namespace App\Domain\Hostname;

use InvalidArgumentException;

/** Canonical exact DNS hostname; reserved-name and public-suffix checks belong to registry policy. */
final readonly class NormalizedHostname
{
    private function __construct(public string $ascii) {}

    public static function fromInput(string $input): self
    {
        // Only ordinary edge spaces and horizontal tabs are permitted whitespace.
        // An explicit trim set leaves NUL and line controls for the rejection check.
        $candidate = trim($input, " \t");
        if ($candidate === '' || preg_match('/[\x00-\x1F\x7F]/', $candidate) === 1 ||
            preg_match('/[:\/\\?#@*\[\]]/', $candidate) === 1 || filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
            throw new InvalidArgumentException('A single exact DNS hostname is required.');
        }

        if (str_ends_with($candidate, '.')) {
            $candidate = substr($candidate, 0, -1);
        }

        if ($candidate === '' || ! function_exists('idn_to_ascii')) {
            throw new InvalidArgumentException('Hostname normalization is unavailable.');
        }

        $ascii = idn_to_ascii(
            $candidate,
            IDNA_USE_STD3_RULES | IDNA_NONTRANSITIONAL_TO_ASCII,
            INTL_IDNA_VARIANT_UTS46,
        );
        if ($ascii === false) {
            throw new InvalidArgumentException('Hostname is not a valid IDNA DNS name.');
        }

        $ascii = strtolower($ascii);
        if (strlen($ascii) > 253 || ! str_contains($ascii, '.')) {
            throw new InvalidArgumentException('Hostname must be an exact multi-label DNS name.');
        }

        foreach (explode('.', $ascii) as $label) {
            if (strlen($label) > 63 || preg_match('/\A[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\z/D', $label) !== 1) {
                throw new InvalidArgumentException('Hostname contains an invalid DNS label.');
            }
        }

        return new self($ascii);
    }

    public function equals(self $other): bool
    {
        return $this->ascii === $other->ascii;
    }
}
