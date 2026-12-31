<?php

declare(strict_types=1);

namespace App\Application\Installation;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/** Acquires only the current database prerequisite for one exact installation attempt. */
final readonly class DatabaseProtectedInstallationReadinessComponentProvider
{
    public function __construct(private ProtectedInstallationDatabaseReadinessContract $database) {}

    public function collect(
        InstallationStagingPlan $plan,
        InstallationStagingReconciliation $reconciliation,
    ): ProtectedInstallationReadinessEvidenceComponent {
        if ($plan->target->value !== $reconciliation->target->value
            || $plan->secretId !== $reconciliation->secretId
            || $plan->generation !== $reconciliation->generation
            || $plan->inputFingerprint !== $reconciliation->inputFingerprint
            || ! hash_equals($plan->computedFingerprint(), $plan->inputFingerprint)) {
            throw new InvalidArgumentException('Protected installation database readiness binding is unavailable.');
        }
        $validUntil = $this->database->assertReady($plan, $reconciliation);
        if ($validUntil->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw new InvalidArgumentException('Protected installation database readiness is expired.');
        }

        return new ProtectedInstallationReadinessEvidenceComponent(
            InstallationReadinessEvidenceState::Verified,
            'database-installation:'.$plan->target->value.':'.$plan->generation.':'.$plan->inputFingerprint,
            $plan->target,
            $plan->secretId,
            $plan->generation,
            $plan->inputFingerprint,
            $validUntil,
        );
    }
}
