<?php

declare(strict_types=1);

namespace App\Application\Installation;

use Carbon\CarbonImmutable;

interface ProtectedInstallationDatabaseReadinessContract
{
    public function assertReady(
        InstallationStagingPlan $plan,
        InstallationStagingReconciliation $reconciliation,
    ): CarbonImmutable;
}
