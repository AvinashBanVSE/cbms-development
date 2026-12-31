<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Returns false only for proven out-of-scope facts; unresolved or ambiguous scope must throw. */
interface NotificationPolicyApplicabilityResolver
{
    public function isApplicable(
        NotificationPolicyRuntimeSelection $policy,
        NotificationEventOccurrence $occurrence,
    ): bool;
}
