<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Application\Execution\CanonicalIngress;
use App\Application\Installation\DatabaseProtectedInstallationReadinessComponentProvider;
use App\Application\Installation\InstallationStagingPlan;
use App\Application\Installation\InstallationStagingReconciliation;
use App\Application\Installation\ProtectedInstallationDatabaseReadinessContract;
use App\Shared\Identity\CanonicalIdentifier;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class DatabaseProtectedInstallationReadinessComponentProviderTest extends TestCase
{
    public function test_database_readiness_is_bound_to_the_exact_staged_installation(): void
    {
        [$plan, $reconciliation] = $this->stagedPlan();
        $validUntil = CarbonImmutable::now()->addMinutes(10);
        $database = new class($plan, $reconciliation, $validUntil) implements ProtectedInstallationDatabaseReadinessContract
        {
            public int $calls = 0;

            public function __construct(
                private readonly InstallationStagingPlan $expectedPlan,
                private readonly InstallationStagingReconciliation $expectedReconciliation,
                private readonly CarbonImmutable $validUntil,
            ) {}

            public function assertReady(
                InstallationStagingPlan $plan,
                InstallationStagingReconciliation $reconciliation,
            ): CarbonImmutable {
                if ($plan !== $this->expectedPlan || $reconciliation !== $this->expectedReconciliation) {
                    throw new InvalidArgumentException('Database readiness received an unexpected installation.');
                }
                $this->calls++;

                return $this->validUntil;
            }
        };

        $component = (new DatabaseProtectedInstallationReadinessComponentProvider($database))->collect($plan, $reconciliation);

        self::assertSame(1, $database->calls);
        self::assertTrue($component->matches($plan, $reconciliation));
        self::assertSame('verified', $component->state->value);
        self::assertSame($validUntil, $component->validUntil);
        self::assertStringContainsString($plan->target->value, $component->reference);
        self::assertStringContainsString($plan->inputFingerprint, $component->reference);
    }

    public function test_database_readiness_component_rejects_expired_database_evidence(): void
    {
        [$plan, $reconciliation] = $this->stagedPlan();
        $database = new class implements ProtectedInstallationDatabaseReadinessContract
        {
            public function assertReady(
                InstallationStagingPlan $plan,
                InstallationStagingReconciliation $reconciliation,
            ): CarbonImmutable {
                return CarbonImmutable::now()->subSecond();
            }
        };

        $this->expectException(InvalidArgumentException::class);
        (new DatabaseProtectedInstallationReadinessComponentProvider($database))->collect($plan, $reconciliation);
    }

    public function test_database_readiness_provider_rejects_plan_mismatch_before_acquisition(): void
    {
        [$plan, $reconciliation] = $this->stagedPlan();
        $database = new class implements ProtectedInstallationDatabaseReadinessContract
        {
            public int $calls = 0;

            public function assertReady(
                InstallationStagingPlan $plan,
                InstallationStagingReconciliation $reconciliation,
            ): CarbonImmutable {
                $this->calls++;

                return CarbonImmutable::now()->addMinute();
            }
        };
        $mismatched = new InstallationStagingReconciliation(
            CanonicalIdentifier::generate(), $plan->secretId, $plan->generation, $plan->inputFingerprint,
            CarbonImmutable::now(),
        );

        try {
            (new DatabaseProtectedInstallationReadinessComponentProvider($database))->collect($plan, $mismatched);
            self::fail('A mismatched staging reconciliation reached database readiness acquisition.');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $database->calls);
        }
    }

    /** @return array{InstallationStagingPlan, InstallationStagingReconciliation} */
    private function stagedPlan(): array
    {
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

        return [$plan, new InstallationStagingReconciliation(
            $plan->target, $plan->secretId, $plan->generation, $plan->inputFingerprint, CarbonImmutable::now(),
        )];
    }
}
