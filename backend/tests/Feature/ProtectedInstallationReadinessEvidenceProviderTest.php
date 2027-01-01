<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\CanonicalIngress;
use App\Application\Installation\FailClosedProtectedInstallationReadinessEvidenceProvider;
use App\Application\Installation\InstallationStagingPlan;
use App\Application\Installation\InstallationStagingReconciliation;
use App\Application\Installation\ProtectedInstallationReadinessEvidenceProvider;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Tests\TestCase;

final class ProtectedInstallationReadinessEvidenceProviderTest extends TestCase
{
    public function test_default_readiness_evidence_provider_is_fail_closed(): void
    {
        $provider = app(ProtectedInstallationReadinessEvidenceProvider::class);
        self::assertInstanceOf(FailClosedProtectedInstallationReadinessEvidenceProvider::class, $provider);

        $draft = new InstallationStagingPlan(
            CanonicalIdentifier::generate(), 'secret-one', 2, 'operator-one',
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
            $plan->target, $plan->secretId, $plan->generation, $plan->inputFingerprint, CarbonImmutable::now(),
        );

        try {
            $provider->collect($plan, $reconciliation);
            self::fail('Readiness evidence was manufactured without a qualified producer.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Protected installation readiness evidence unavailable.', $exception->getMessage());
        }
    }
}
