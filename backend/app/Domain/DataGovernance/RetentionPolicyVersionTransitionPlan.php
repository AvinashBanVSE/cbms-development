<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;

/** Version transition intent; publication does not select an effective policy. */
final readonly class RetentionPolicyVersionTransitionPlan
{
    public function __construct(
        public CanonicalIdentifier $versionId,
        public RetentionPolicyVersionState $from,
        public RetentionPolicyVersionState $to,
    ) {}
}
