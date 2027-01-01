<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\CanonicalIngress;
use App\Application\Installation\InstallationStagingPlan;
use App\Application\Installation\InstallationStagingReconciliation;
use App\Application\Installation\ProtectedInstallationDatabaseReadiness;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ProtectedInstallationDatabaseReadinessTest extends TestCase
{
    public function test_database_readiness_is_a_concrete_non_serving_component(): void
    {
        self::assertInstanceOf(ProtectedInstallationDatabaseReadiness::class, new ProtectedInstallationDatabaseReadiness);
    }

    public function test_database_readiness_rejects_a_plan_reconciliation_mismatch_before_database_access(): void
    {
        $draft = new InstallationStagingPlan(
            CanonicalIdentifier::generate(), 'secret-one', 1, 'operator-one',
            CanonicalIngress::fromVerifiedMapping('cbmsys.in', 'cbmsys.in', 'platform', 1),
            'authorization', 'Legal', 'Private Limited', 'Trading', 'Association',
            [CanonicalIdentifier::generate()], CanonicalIdentifier::generate(), 'owner@example.test',
            'both_required', str_repeat('0', 64),
        );
        $plan = new InstallationStagingPlan(
            $draft->target, $draft->secretId, $draft->generation, $draft->operatorReference,
            $draft->ingress, $draft->operatorAuthorization, $draft->legalName, $draft->legalForm,
            $draft->professionalName, $draft->professionalAssociationReference, $draft->owners,
            $draft->accountSubject, $draft->email, $draft->credentialMode, $draft->computedFingerprint(),
        );
        $reconciliation = new InstallationStagingReconciliation(
            CanonicalIdentifier::generate(), $plan->secretId, $plan->generation, $plan->inputFingerprint,
            CarbonImmutable::now(),
        );

        $this->expectException(InvalidArgumentException::class);
        (new ProtectedInstallationDatabaseReadiness)->assertReady($plan, $reconciliation);
    }
}
