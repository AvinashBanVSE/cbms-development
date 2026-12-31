<?php

declare(strict_types=1);

namespace App\Application\Installation;

use InvalidArgumentException;

final class FailClosedInstallationOwnerDeliveryReconciler implements InstallationOwnerDeliveryReconciler
{
    public function reconcile(
        InstallationStagingPlan $plan,
        string $setup,
        string $purpose,
        string $deliveryReference,
    ): InstallationOwnerDeliveryReconciliation {
        throw new InvalidArgumentException('Qualified owner delivery reconciliation unavailable.');
    }
}
