<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

interface NotificationPolicyEffectiveVersionReader
{
    /** Resolve only the policy's exact active effective version; unavailable bindings fail closed. */
    public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection;
}
