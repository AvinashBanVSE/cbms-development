<?php

declare(strict_types=1);

namespace App\Application\Storage;

use InvalidArgumentException;

/** Carries exact non-passing scan evidence to an owning quarantine/recovery boundary. */
final class ObjectStorageContentValidationFailure extends InvalidArgumentException
{
    public function __construct(public readonly ObjectStorageContentScanResult $scan)
    {
        if ($scan->state === ObjectStorageContentScanState::Passed) {
            throw new InvalidArgumentException('A passed scan is not a content-validation failure.');
        }
        parent::__construct('Object storage content validation unavailable.');
    }
}
