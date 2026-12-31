<?php

declare(strict_types=1);

namespace App\Application\Communication;

/** Current authority boundary for each digest item before it enters aggregate membership. */
interface NotificationDigestItemEligibilityGuard
{
    public function admit(
        NotificationDigestItemEligibilityRequest $request,
    ): NotificationDigestItemEligibilityEvidence;

    public function revalidate(
        NotificationDigestItemEligibilityRequest $request,
    ): NotificationDigestItemEligibilityEvidence;
}
