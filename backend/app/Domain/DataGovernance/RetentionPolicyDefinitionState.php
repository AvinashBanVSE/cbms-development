<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Group 13.11 retention-policy definition states; Archived is terminal. */
enum RetentionPolicyDefinitionState: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Inactive = 'inactive';
    case Archived = 'archived';
}
