<?php

declare(strict_types=1);

namespace App\Application\Installation;

interface InstallationOwnerDeliveryReconciler
{
    /** Must use authoritative provider evidence; unknown outcomes remain unknown. */
    public function reconcile(
        InstallationStagingPlan $plan,
        string $setup,
        string $purpose,
        string $deliveryReference,
    ): InstallationOwnerDeliveryReconciliation;
}
