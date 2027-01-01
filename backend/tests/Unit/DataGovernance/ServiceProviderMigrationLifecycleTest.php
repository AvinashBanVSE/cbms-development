<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\ServiceProviderMigrationEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ServiceProviderMigrationLifecycleTest extends TestCase
{
    public function test_complete_verified_continuity_evidence_yields_a_non_mutating_cutover_plan(): void
    {
        $operation = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $source = CanonicalIdentifier::generate();
        $destination = CanonicalIdentifier::generate();

        $plan = ServiceProviderMigrationLifecycle::plan(
            $operation, $organization, $source, $destination, 4, $this->evidence(),
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($organization, $plan->organizationId);
        self::assertSame($source, $plan->sourceProviderId);
        self::assertSame($destination, $plan->destinationProviderId);
        self::assertSame(4, $plan->expectedRelationshipVersion);
        self::assertTrue($plan->preservesBusinessIdentityOwnershipAndStructure);
        self::assertTrue($plan->requiresAtomicRelationshipCutover);
        self::assertTrue($plan->requiresFormerProviderAccessFence);
    }

    public function test_any_unresolved_or_failed_continuity_gate_blocks_planning(): void
    {
        $gates = [
            'completeAuthorizedScopeInventoried',
            'businessIdentityOwnershipAndTenantRightsPreserved',
            'structureRelationshipsAndHistoryPreserved',
            'dataFilesConfigurationAndDependenciesVerified',
            'currentMigrationAuthorityVerified',
            'commercialContinuityVerified',
            'destinationCapacityVerified',
            'financialProvenancePreserved',
            'pendingOperationsReconciled',
            'destinationProviderEligible',
            'hostBrandAndRoutingRevalidated',
            'formerProviderAccessFenced',
        ];

        foreach ($gates as $gate) {
            $values = array_fill_keys($gates, true);
            $values[$gate] = null;
            $evidence = new ServiceProviderMigrationEvidence(...array_values($values));

            try {
                $this->plan($evidence);
                self::fail("Migration planning ignored unresolved gate {$gate}.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_same_provider_or_stale_relationship_version_is_rejected(): void
    {
        $operation = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $provider = CanonicalIdentifier::generate();
        try {
            ServiceProviderMigrationLifecycle::plan(
                $operation, $organization, $provider, $provider, 1, $this->evidence(),
            );
            self::fail('A same-provider migration was planned.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
        }

        try {
            $this->plan($this->evidence(), expectedRelationshipVersion: 0);
            self::fail('A stale or missing relationship version was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
        }
    }

    private function plan(ServiceProviderMigrationEvidence $evidence, int $expectedRelationshipVersion = 1): object
    {
        return ServiceProviderMigrationLifecycle::plan(
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(),
            $expectedRelationshipVersion,
            $evidence,
        );
    }

    private function evidence(): ServiceProviderMigrationEvidence
    {
        return new ServiceProviderMigrationEvidence(
            true, true, true, true, true, true, true, true, true, true, true, true,
        );
    }
}
