<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Default until the owning scope and membership authorities are connected. */
final class FailClosedNotificationPolicyApplicabilityResolver implements NotificationPolicyApplicabilityResolver
{
    public function isApplicable(
        NotificationPolicyRuntimeSelection $policy,
        NotificationEventOccurrence $occurrence,
    ): bool {
        throw new InvalidArgumentException('Notification policy applicability authority is unavailable.');
    }
}
