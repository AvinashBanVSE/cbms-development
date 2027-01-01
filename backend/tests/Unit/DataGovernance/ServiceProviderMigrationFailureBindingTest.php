<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Application\DataGovernance\ServiceProviderMigrationFailureBinding;
use App\Domain\DataGovernance\ServiceProviderMigrationEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationFailureEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationFailureLifecycle;
use App\Domain\DataGovernance\ServiceProviderMigrationFailureRecoveryPlan;
use App\Domain\DataGovernance\ServiceProviderMigrationLifecycle;
use App\Domain\DataGovernance\ServiceProviderMigrationPlan;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ServiceProviderMigrationFailureBindingTest extends TestCase
{
    public function test_reconciled_failure_is_bound_to_its_exact_migration_attempt(): void
    {
        [$migration, $evidence, $failure] = $this->migrationAndFailure();

        ServiceProviderMigrationFailureBinding::assertMatches($migration, $failure, $evidence);
        self::assertSame($migration->operationId, $failure->attemptId);
        self::assertTrue($failure->preservesPriorRelationship);
        self::assertTrue($failure->keepsDestinationNonAuthoritative);
    }

    public function test_failure_for_another_attempt_or_tampered_evidence_is_rejected(): void
    {
        [$migration, $evidence, $failure] = $this->migrationAndFailure();
        $otherMigration = new ServiceProviderMigrationPlan(
            CanonicalIdentifier::generate(),
            $migration->organizationId,
            $migration->sourceProviderId,
            $migration->destinationProviderId,
            $migration->expectedRelationshipVersion,
            $migration->migrationContinuityEvidenceReference,
            $migration->mandatoryAuditEvidenceReference,
            true, true, true, true, true, true, true, true, true, true,
        );
        $ineligibleMigration = new ServiceProviderMigrationPlan(
            $migration->operationId,
            $migration->organizationId,
            $migration->sourceProviderId,
            $migration->destinationProviderId,
            $migration->expectedRelationshipVersion,
            $migration->migrationContinuityEvidenceReference,
            $migration->mandatoryAuditEvidenceReference,
            true, true, true, true, true, true, true, false, true, true,
        );
        $tampered = new ServiceProviderMigrationFailureEvidence(
            $evidence->attemptId,
            $evidence->organizationId,
            $evidence->sourceProviderId,
            $evidence->destinationProviderId,
            $evidence->expectedRelationshipVersion,
            $evidence->actualRelationshipVersion,
            $evidence->actualCurrentProviderId,
            $evidence->outcomeDefinitive,
            $evidence->outcomeReconciled,
            $evidence->priorRelationshipPreserved,
            $evidence->destinationRelationshipActivated,
            $evidence->failureEvidenceReference,
            'audit:tampered-failure',
        );

        foreach ([
            [$otherMigration, $failure, $evidence],
            [$ineligibleMigration, $failure, $evidence],
            [$migration, $failure, $tampered],
        ] as [$plan, $recovery, $actualEvidence]) {
            try {
                ServiceProviderMigrationFailureBinding::assertMatches($plan, $recovery, $actualEvidence);
                self::fail('Failure evidence outside the exact migration attempt was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Service Provider migration failure does not match its eligible plan.', $exception->getMessage());
            }
        }
    }

    /** @return array{ServiceProviderMigrationPlan, ServiceProviderMigrationFailureEvidence, ServiceProviderMigrationFailureRecoveryPlan} */
    private function migrationAndFailure(): array
    {
        $attempt = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $source = CanonicalIdentifier::generate();
        $destination = CanonicalIdentifier::generate();
        $version = 5;
        $migrationEvidence = new ServiceProviderMigrationEvidence(
            $attempt, $organization, $source, $destination, $version,
            true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true, true,
            'evidence:migration-continuity-failure-binding', 'audit:migration-request-failure-binding',
        );
        $migration = ServiceProviderMigrationLifecycle::plan(
            $attempt, $organization, $source, $destination, $version, $migrationEvidence,
        );
        $evidence = new ServiceProviderMigrationFailureEvidence(
            $attempt, $organization, $source, $destination, $version, $version, $source,
            true, true, true, false,
            'evidence:migration-failure-binding', 'audit:migration-failure-binding',
        );
        $failure = ServiceProviderMigrationFailureLifecycle::preservePriorState(
            $attempt, $organization, $source, $destination, $version, $evidence,
        );

        return [$migration, $evidence, $failure];
    }
}
