<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ServiceProviderMigrationOutcomeBinding;
use App\Domain\DataGovernance\ServiceProviderMigrationOutcomeEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationOutcomeLifecycle;
use App\Domain\DataGovernance\ServiceProviderMigrationOutcomePlan;
use App\Domain\DataGovernance\ServiceProviderMigrationPlan;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ServiceProviderMigrationOutcomeBindingTest extends TestCase
{
    public function test_confirmed_cutover_is_bound_to_exact_eligible_migration_plan(): void
    {
        [$migration, $evidence] = $this->migrationAndEvidence();
        $outcome = ServiceProviderMigrationOutcomeLifecycle::confirmCutover(
            $migration->operationId,
            $migration->organizationId,
            $migration->sourceProviderId,
            $migration->destinationProviderId,
            $migration->expectedRelationshipVersion,
            $evidence,
        );

        ServiceProviderMigrationOutcomeBinding::assertMatches($migration, $outcome, $evidence);
        self::assertTrue($outcome->destinationIsCurrentProvider);
        self::assertTrue($outcome->formerProviderAccessIsFenced);
    }

    public function test_outcome_for_another_plan_or_without_all_cutover_fences_is_rejected(): void
    {
        [$migration, $evidence] = $this->migrationAndEvidence();
        $outcome = ServiceProviderMigrationOutcomeLifecycle::confirmCutover(
            $migration->operationId,
            $migration->organizationId,
            $migration->sourceProviderId,
            $migration->destinationProviderId,
            $migration->expectedRelationshipVersion,
            $evidence,
        );
        $otherPlan = new ServiceProviderMigrationPlan(
            CanonicalIdentifier::generate(),
            $migration->organizationId,
            $migration->sourceProviderId,
            $migration->destinationProviderId,
            $migration->expectedRelationshipVersion,
            $migration->migrationContinuityEvidenceReference,
            $migration->mandatoryAuditEvidenceReference,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
            true,
        );

        foreach ([
            [$otherPlan, $outcome, $evidence],
            [$migration, new ServiceProviderMigrationOutcomePlan(
                $outcome->operationId, $outcome->organizationId, $outcome->sourceProviderId, $outcome->destinationProviderId,
                $outcome->expectedRelationshipVersion, 'evidence:tampered-continuity',
                $outcome->actualRelationshipVersion, $outcome->outcomeEvidenceReference,
                'audit:tampered-migration-outcome',
                false, $outcome->formerProviderAccessIsFenced, $outcome->continuityEvidenceIsComplete,
            ), $evidence],
        ] as [$plan, $actualOutcome, $actualEvidence]) {
            try {
                ServiceProviderMigrationOutcomeBinding::assertMatches($plan, $actualOutcome, $actualEvidence);
                self::fail('Mismatched provider cutover outcome was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Service Provider migration outcome does not match its eligible plan.', $exception->getMessage());
            }
        }
    }

    public function test_retry_outcome_preserves_and_binds_prior_failure_lineage(): void
    {
        $operation = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $source = CanonicalIdentifier::generate();
        $destination = CanonicalIdentifier::generate();
        $priorAttempt = CanonicalIdentifier::generate();
        $priorFailure = 'evidence:migration-failure-2';
        $priorAudit = 'audit:migration-failure-2';
        $migration = new ServiceProviderMigrationPlan(
            $operation, $organization, $source, $destination, 8,
            'evidence:migration-continuity-2', 'audit:migration-request-2',
            true, true, true, true, true, true, true, true, true, true,
            $priorAttempt, $priorFailure, $priorAudit,
        );
        $evidence = new ServiceProviderMigrationOutcomeEvidence(
            $operation, $organization, $source, $destination, 8, 'evidence:migration-continuity-2', 9, $destination,
            true, true, true, true, true, true, true, true,
            'evidence:migration-outcome-2', 'audit:migration-outcome-2',
            $priorAttempt, $priorFailure, $priorAudit,
        );
        $outcome = ServiceProviderMigrationOutcomeLifecycle::confirmCutover(
            $operation, $organization, $source, $destination, 8, $evidence,
        );

        ServiceProviderMigrationOutcomeBinding::assertMatches($migration, $outcome, $evidence);
        self::assertSame($priorAttempt, $outcome->priorFailedAttemptId);
        self::assertSame($priorFailure, $outcome->priorFailureEvidenceReference);
        self::assertSame($priorAudit, $outcome->priorFailureAuditEvidenceReference);
        self::assertSame('evidence:migration-continuity-2', $outcome->migrationContinuityEvidenceReference);
    }

    /** @return array{ServiceProviderMigrationPlan, ServiceProviderMigrationOutcomeEvidence} */
    private function migrationAndEvidence(): array
    {
        $operation = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $source = CanonicalIdentifier::generate();
        $destination = CanonicalIdentifier::generate();
        $evidence = new ServiceProviderMigrationOutcomeEvidence(
            $operation, $organization, $source, $destination, 4, 'evidence:migration-continuity-1', 5, $destination,
            true, true, true, true, true, true, true, true, 'evidence:migration-outcome-1',
            'audit:migration-outcome-1',
        );
        $migration = new ServiceProviderMigrationPlan(
            $operation, $organization, $source, $destination, 4, 'evidence:migration-continuity-1', 'audit:migration-request-1',
            true, true, true, true, true, true, true, true, true, true,
        );

        return [$migration, $evidence];
    }
}
