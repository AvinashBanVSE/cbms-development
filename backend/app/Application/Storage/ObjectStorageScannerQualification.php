<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/** A current qualification fact supplied by the scanner governance owner. */
final readonly class ObjectStorageScannerQualification
{
    public function __construct(public string $reference, public string $version)
    {
        if (preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $reference) !== 1
            || preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,79}$/D', $version) !== 1) {
            throw new InvalidArgumentException('Object storage scanner qualification is unavailable.');
        }
    }
}
