<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

enum RecordTypeContractVersionState: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Discarded = 'discarded';
}
