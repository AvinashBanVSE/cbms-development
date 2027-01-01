<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** A published retention-policy version is immutable; discarded drafts are terminal. */
enum RetentionPolicyVersionState: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Discarded = 'discarded';
}
