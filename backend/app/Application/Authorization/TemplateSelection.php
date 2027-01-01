<?php

declare(strict_types=1);

namespace App\Application\Authorization;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

final readonly class TemplateSelection
{
    public function __construct(public CanonicalIdentifier $id, public int $version)
    {
        if ($version < 1) {
            throw new InvalidArgumentException('Invalid template selection version.');
        }
    }
}
