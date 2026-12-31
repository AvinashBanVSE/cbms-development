<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Shared\Identity\CanonicalIdentifier;

interface NotificationPolicyEffectiveVersionReader
{
    /** Resolve only the policy's exact active effective version; unavailable bindings fail closed. */
    public function currentForPolicy(CanonicalIdentifier $policy): NotificationPolicyRuntimeSelection;

    /** Resolve a version only when it is still the exact active effective version of its policy. */
    public function currentForVersion(CanonicalIdentifier $version): NotificationPolicyRuntimeSelection;

    /** @return list<NotificationPolicyRuntimeSelection> Active exact event/purpose bindings in stable order. */
    public function activeForEvent(
        CanonicalIdentifier $eventDefinition,
        int $eventDefinitionRevision,
        string $purpose,
    ): array;
}
