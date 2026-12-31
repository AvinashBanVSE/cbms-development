<?php

declare(strict_types=1);

namespace App\Application\Communication;

use App\Application\Authorization\RoleOwner;
use App\Shared\Identity\CanonicalIdentifier;

/** Exact currently effective, active policy snapshot for event processing. */
final readonly class NotificationPolicyRuntimeSelection
{
    public function __construct(
        public CanonicalIdentifier $policyId,
        public CanonicalIdentifier $versionId,
        public NotificationPolicyConfiguration $configuration,
        public NotificationEventDefinitionContract $eventDefinition,
        public int $policyRevision,
        public int $policyVersionRevision,
        public int $effectiveGeneration,
        public ?RoleOwner $owner = null,
    ) {}
}
