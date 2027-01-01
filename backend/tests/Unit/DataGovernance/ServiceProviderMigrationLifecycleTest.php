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
        self::assertSame('audit:migration-request-1', $plan->mandatoryAuditEvidenceReference);
        self::assertTrue($plan->preservesBusinessIdentityOwnershipAndStructure);
        self::assertTrue($plan->requiresAtomicRelationshipCutover);
        self::assertTrue($plan->requiresFormerProviderAccessFence);
        self::assertTrue($plan->requiresPriorStatePreservationOnFailedCutover);
        self::assertTrue($plan->requiresOutcomeReconciliationBeforeRetry);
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
            $values = array_fill_keys($gates, true);
            $values[$gate] = null;
            $operation = CanonicalIdentifier::generate();
            $organization = CanonicalIdentifier::generate();
            $source = CanonicalIdentifier::generate();
            $destination = CanonicalIdentifier::generate();
            $evidence = new ServiceProviderMigrationEvidence(
                $operation, $organization, $source, $destination, 1,
                ...array_merge(array_values($values), ['migration:continuity-evidence-1', 'audit:migration-request-1']),
            );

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
                $operation, $organization, $provider, $provider, 1,
                $this->evidence($operation, $organization, $provider, $provider),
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

        try {
            $this->plan($this->evidence(), expectedRelationshipVersion: PHP_INT_MAX);
            self::fail('A relationship version without a representable successor was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
        }

        try {
            $this->plan($this->evidence(mandatoryAuditEvidenceReference: 'unsafe audit reference'));
            self::fail('Migration planning accepted unsafe mandatory audit evidence.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
        }
    }

    public function test_evidence_cannot_be_reused_for_another_operation_scope_provider_pair_or_version(): void
    {
        $operation = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $source = CanonicalIdentifier::generate();
        $destination = CanonicalIdentifier::generate();
        $evidence = $this->evidence($operation, $organization, $source, $destination, 3);

        $cases = [
            [CanonicalIdentifier::generate(), $organization, $source, $destination, 3],
            [$operation, CanonicalIdentifier::generate(), $source, $destination, 3],
            [$operation, $organization, CanonicalIdentifier::generate(), $destination, 3],
            [$operation, $organization, $source, CanonicalIdentifier::generate(), 3],
            [$operation, $organization, $source, $destination, 4],
        ];

        foreach ($cases as [$requestOperation, $requestOrganization, $requestSource, $requestDestination, $version]) {
            try {
                ServiceProviderMigrationLifecycle::plan(
                    $requestOperation, $requestOrganization, $requestSource, $requestDestination, $version, $evidence,
                );
                self::fail('Migration evidence was reused for another operation, scope, provider pair or version.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
            }
        }
    }

    private function plan(ServiceProviderMigrationEvidence $evidence, int $expectedRelationshipVersion = 1): object
    {
        return ServiceProviderMigrationLifecycle::plan(
            $evidence->operationId,
            $evidence->organizationId,
            $evidence->sourceProviderId,
            $evidence->destinationProviderId,
            $expectedRelationshipVersion,
            $evidence,
        );
    }

    private function evidence(
        ?CanonicalIdentifier $operation = null,
        ?CanonicalIdentifier $organization = null,
        ?CanonicalIdentifier $source = null,
        ?CanonicalIdentifier $destination = null,
        int $version = 1,
        string $mandatoryAuditEvidenceReference = 'audit:migration-request-1',
    ): ServiceProviderMigrationEvidence {
        return new ServiceProviderMigrationEvidence(
            $operation ?? CanonicalIdentifier::generate(),
            $organization ?? CanonicalIdentifier::generate(),
            $source ?? CanonicalIdentifier::generate(),
            $destination ?? CanonicalIdentifier::generate(),
            $version,
            true, true, true, true, true, true, true, true, true, true, true, true,
            true, true, true, true, true, 'migration:continuity-evidence-1', $mandatoryAuditEvidenceReference,
        );
    }
}
