<?php

declare(strict_types=1);

namespace App\Application\Storage;

enum ObjectStorageInspectionOutcome: string
{
    case Clear = 'clear';
    case Malicious = 'malicious';
    case Unavailable = 'unavailable';
}
