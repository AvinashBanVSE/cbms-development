<?php

declare(strict_types=1);

namespace App\Application\Storage;

interface ObjectStorageScannerQualificationReader
{
    /** Returns current, independently established qualification or null when unavailable. */
    public function current(): ?ObjectStorageScannerQualification;
}
