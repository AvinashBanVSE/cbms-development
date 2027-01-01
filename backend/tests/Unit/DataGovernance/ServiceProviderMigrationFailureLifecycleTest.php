<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\ServiceProviderMigrationFailureEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationFailureLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ServiceProviderMigrationFailureLifecycleTest extends TestCase
{
    public function test_reconciled_failed_cutover_preserves_source_and_requires_a_fresh_separate_retry(): void
    {
        [$attempt, $organization, $source, $destination, $version, $evidence] = $this->migrationFailure();

        $plan = ServiceProviderMigrationFailureLifecycle::preservePriorState(
            $attempt, $organization, $source, $destination, $version, $evidence,
        );

        self::assertSame($attempt, $plan->attemptId);
        self::assertSame($source, $plan->sourceProviderId);
        self::assertSame($destination, $plan->destinationProviderId);
        self::assertTrue($plan->preservesPriorRelationship);
        self::assertTrue($plan->keepsDestinationNonAuthoritative);
        self::assertTrue($plan->requiresFreshAuthorityAndContinuityBeforeRetry);
        self::assertTrue($plan->retryRequiresSeparateOperation);
        self::assertSame('audit:migration-failure-1', $plan->mandatoryAuditEvidenceReference);
    }

    public function test_unknown_or_successful_cutover_outcome_cannot_produce_failure_recovery_plan(): void
    {
        [$attempt, $organization, $source, $destination, $version] = $this->migrationFailure();
        foreach ([
            new ServiceProviderMigrationFailureEvidence(
                $attempt, $organization, $source, $destination, $version, $version, $source,
                null, true, true, false, 'evidence:migration-failure-1', 'audit:migration-failure-1',
            ),
            new ServiceProviderMigrationFailureEvidence(
                $attempt, $organization, $source, $destination, $version, $version, $source,
                true, false, true, false, 'evidence:migration-failure-2', 'audit:migration-failure-1',
            ),
            new ServiceProviderMigrationFailureEvidence(
                $attempt, $organization, $source, $destination, $version, $version, $source,
                true, true, false, true, 'evidence:migration-failure-3', 'audit:migration-failure-1',
            ),
            new ServiceProviderMigrationFailureEvidence(
                $attempt, $organization, $source, $destination, $version, $version + 1, $source,
                true, true, true, false, 'evidence:migration-failure-4', 'audit:migration-failure-1',
            ),
            new ServiceProviderMigrationFailureEvidence(
                $attempt, $organization, $source, $destination, $version, $version, $destination,
                true, true, true, false, 'evidence:migration-failure-5', 'audit:migration-failure-1',
            ),
            new ServiceProviderMigrationFailureEvidence(
                $attempt, $organization, $source, $destination, $version, $version, $source,
                true, true, true, false, 'evidence:migration-failure-6', 'unsafe audit reference',
            ),
        ] as $evidence) {
            $this->assertRejected($attempt, $organization, $source, $destination, $version, $evidence);
        }
    }

    public function test_failure_evidence_cannot_be_reused_for_another_attempt_or_relationship_version(): void
    {
        [$attempt, $organization, $source, $destination, $version, $evidence] = $this->migrationFailure();

        $this->assertRejected(CanonicalIdentifier::generate(), $organization, $source, $destination, $version, $evidence);
        $this->assertRejected($attempt, $organization, $source, $destination, $version + 1, $evidence);
    }

    /** @return array{CanonicalIdentifier, CanonicalIdentifier, CanonicalIdentifier, CanonicalIdentifier, int, ServiceProviderMigrationFailureEvidence} */
    private function migrationFailure(): array
    {
        $attempt = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $source = CanonicalIdentifier::generate();
        $destination = CanonicalIdentifier::generate();
        $version = 4;
        $evidence = new ServiceProviderMigrationFailureEvidence(
            $attempt, $organization, $source, $destination, $version, $version, $source,
            true, true, true, false, 'evidence:migration-failure-1', 'audit:migration-failure-1',
        );

        return [$attempt, $organization, $source, $destination, $version, $evidence];
    }

    private function assertRejected(
        CanonicalIdentifier $attempt,
        CanonicalIdentifier $organization,
        CanonicalIdentifier $source,
        CanonicalIdentifier $destination,
        int $version,
        ServiceProviderMigrationFailureEvidence $evidence,
    ): void {
        try {
            ServiceProviderMigrationFailureLifecycle::preservePriorState(
                $attempt, $organization, $source, $destination, $version, $evidence,
            );
            self::fail('Unreconciled or mismatched migration failure was accepted.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration failure is not reconciled.', $exception->getMessage());
        }
    }
}
