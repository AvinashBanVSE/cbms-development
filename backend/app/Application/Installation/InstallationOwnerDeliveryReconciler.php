<?php

declare(strict_types=1);

namespace App\Application\Installation;

interface InstallationOwnerDeliveryReconciler
{
    /** Must bind provider evidence to target, generation, input fingerprint, setup, purpose and delivery reference. */
    public function reconcile(
        InstallationStagingPlan $plan,
        string $setup,
        string $purpose,
        string $deliveryReference,
    ): InstallationOwnerDeliveryReconciliation;
}
