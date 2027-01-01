<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum RecordTypeDefinitionState: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Inactive = 'inactive';
    case Archived = 'archived';
}
