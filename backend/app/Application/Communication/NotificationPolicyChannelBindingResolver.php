<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

/** Resolves the exact current published channel contract referenced by a policy. */
interface NotificationPolicyChannelBindingResolver
{
    public function current(CanonicalIdentifier $catalogue): NotificationPolicyChannelBinding;
}
