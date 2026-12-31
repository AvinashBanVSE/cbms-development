<?php

declare(strict_types=1);

namespace App\Application\Communication;

use InvalidArgumentException;

/** Production-safe default until an authoritative item disclosure reader is integrated. */
final class FailClosedNotificationDigestItemEligibilityGuard implements NotificationDigestItemEligibilityGuard
{
    public function admit(
        NotificationDigestItemEligibilityRequest $request,
    ): NotificationDigestItemEligibilityEvidence {
        throw new InvalidArgumentException('Notification digest item eligibility authority is unavailable.');
    }

    public function revalidate(
        NotificationDigestItemEligibilityRequest $request,
    ): NotificationDigestItemEligibilityEvidence {
        throw new InvalidArgumentException('Notification digest item eligibility authority is unavailable.');
    }
}
