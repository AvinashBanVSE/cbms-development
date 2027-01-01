<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\DataGovernance\ServiceProviderMigrationEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use Tests\TestCase;

final class ServiceProviderMigrationLifecycleTest extends TestCase
{
    public function test_complete_verified_continuity_evidence_yields_a_non_mutating_cutover_plan(): void
    {
        $operation = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $source = CanonicalIdentifier::generate();
        $destination = CanonicalIdentifier::generate();
        $evidence = $this->evidence($operation, $organization, $source, $destination, 4);

        $plan = ServiceProviderMigrationLifecycle::plan(
            $operation, $organization, $source, $destination, 4, $evidence,
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($organization, $plan->organizationId);
        self::assertSame($source, $plan->sourceProviderId);
        self::assertSame($destination, $plan->destinationProviderId);
        self::assertSame(4, $plan->expectedRelationshipVersion);
        self::assertSame('migration:continuity-evidence-1', $plan->migrationContinuityEvidenceReference);
        self::assertTrue($plan->preservesBusinessIdentityOwnershipAndStructure);
        self::assertTrue($plan->requiresAtomicRelationshipCutover);
        self::assertTrue($plan->requiresFormerProviderAccessFence);
        self::assertTrue($plan->preservesSupportTicketIdentityConversationAndSlaHistory);
        self::assertTrue($plan->requiresEligibleSupportTicketHandover);
        self::assertTrue($plan->requiresSupportRelationshipGenerationFencing);
        self::assertTrue($plan->requiresPendingSupportWorkRevalidation);
        self::assertTrue($plan->excludesRestrictedSupportDataFromHandover);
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
            'supportTicketIdentityConversationAndSlaHistoryPreserved',
            'eligibleSupportTicketsAndHandoverScopeVerified',
            'providerResponsibilityIntervalsPreserved',
            'supportPendingWorkRevalidated',
            'restrictedSupportDataExcludedFromHandover',
        ];

        foreach ($gates as $gate) {
            $operation = CanonicalIdentifier::generate();
            $organization = CanonicalIdentifier::generate();
            $source = CanonicalIdentifier::generate();
            $destination = CanonicalIdentifier::generate();
            $evidence = $this->evidence(
                $operation, $organization, $source, $destination, 1, [$gate => null],
            );

            try {
                ServiceProviderMigrationLifecycle::plan(
                    $operation, $organization, $source, $destination, 1, $evidence,
                );
                self::fail("Migration planning ignored unresolved gate {$gate}.");
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
            }
        }
    }

    public function test_malformed_continuity_evidence_reference_blocks_planning(): void
    {
        foreach (['', "migration:\nunsafe", "migration:\xFFunsafe"] as $reference) {
            $operation = CanonicalIdentifier::generate();
            $organization = CanonicalIdentifier::generate();
            $source = CanonicalIdentifier::generate();
            $destination = CanonicalIdentifier::generate();
            $evidence = $this->evidence(
                $operation, $organization, $source, $destination, 1, [], $reference,
            );

            try {
                ServiceProviderMigrationLifecycle::plan(
                    $operation, $organization, $source, $destination, 1, $evidence,
                );
                self::fail('Malformed migration continuity reference was accepted.');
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
                $operation, $organization, $provider, $provider, 1,
                $this->evidence($operation, $organization, $provider, $provider),
            );
            self::fail('A same-provider migration was planned.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
        }

        $evidence = $this->evidence($operation, $organization, $provider, CanonicalIdentifier::generate());
        try {
            ServiceProviderMigrationLifecycle::plan(
                $evidence->operationId,
                $evidence->organizationId,
                $evidence->sourceProviderId,
                $evidence->destinationProviderId,
                0,
                $evidence,
            );
            self::fail('A stale or missing relationship version was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
        }
    }

    /** @param array<string, ?bool> $gateOverrides */
    private function evidence(
        ?CanonicalIdentifier $operation = null,
        ?CanonicalIdentifier $organization = null,
        ?CanonicalIdentifier $source = null,
        ?CanonicalIdentifier $destination = null,
        int $version = 1,
        array $gateOverrides = [],
        string $reference = 'migration:continuity-evidence-1',
    ): ServiceProviderMigrationEvidence {
        $gates = array_replace(array_fill_keys([
            'completeAuthorizedScopeInventoried', 'businessIdentityOwnershipAndTenantRightsPreserved',
            'structureRelationshipsAndHistoryPreserved', 'dataFilesConfigurationAndDependenciesVerified',
            'currentMigrationAuthorityVerified', 'commercialContinuityVerified', 'destinationCapacityVerified',
            'financialProvenancePreserved', 'pendingOperationsReconciled', 'destinationProviderEligible',
            'hostBrandAndRoutingRevalidated', 'formerProviderAccessFenced',
            'supportTicketIdentityConversationAndSlaHistoryPreserved', 'eligibleSupportTicketsAndHandoverScopeVerified',
            'providerResponsibilityIntervalsPreserved', 'supportPendingWorkRevalidated',
            'restrictedSupportDataExcludedFromHandover',
        ], true), $gateOverrides);

        return new ServiceProviderMigrationEvidence(
            $operation ?? CanonicalIdentifier::generate(),
            $organization ?? CanonicalIdentifier::generate(),
            $source ?? CanonicalIdentifier::generate(),
            $destination ?? CanonicalIdentifier::generate(),
            $version,
            ...array_merge(array_values($gates), [$reference]),
        );
    }
}
