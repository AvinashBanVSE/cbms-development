<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\ServiceProviderMigrationEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationFailureEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationFailureLifecycle;
use App\Domain\DataGovernance\ServiceProviderMigrationFailureRecoveryPlan;
use App\Domain\DataGovernance\ServiceProviderMigrationRetryLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ServiceProviderMigrationRetryLifecycleTest extends TestCase
{
    public function test_retry_requires_a_separate_operation_and_fresh_complete_continuity_evidence(): void
    {
        [$failurePlan, $source, $destination] = $this->failurePlan();
        $retryOperation = CanonicalIdentifier::generate();
        $freshEvidence = $this->migrationEvidence(
            $retryOperation,
            $failurePlan->organizationId,
            $source,
            $destination,
            $failurePlan->expectedRelationshipVersion,
        );

        $retry = ServiceProviderMigrationRetryLifecycle::planRetry($retryOperation, $failurePlan, $freshEvidence);

        self::assertSame($retryOperation, $retry->operationId);
        self::assertSame($source, $retry->sourceProviderId);
        self::assertSame($destination, $retry->destinationProviderId);
        self::assertSame($failurePlan->expectedRelationshipVersion, $retry->expectedRelationshipVersion);
        self::assertSame($failurePlan->attemptId, $retry->priorFailedAttemptId);
        self::assertSame($failurePlan->failureEvidenceReference, $retry->priorFailureEvidenceReference);
        self::assertSame($failurePlan->mandatoryAuditEvidenceReference, $retry->priorFailureAuditEvidenceReference);
        self::assertTrue($retry->requiresAtomicRelationshipCutover);
        self::assertTrue($retry->requiresFormerProviderAccessFence);
    }

    public function test_retry_rejects_failure_recovery_plan_without_valid_preservation_reference(): void
    {
        [$failurePlan, $source, $destination] = $this->failurePlan();
        $invalidFailurePlan = new ServiceProviderMigrationFailureRecoveryPlan(
            $failurePlan->attemptId,
            $failurePlan->organizationId,
            $source,
            $destination,
            $failurePlan->expectedRelationshipVersion,
            'invalid-reference',
            $failurePlan->mandatoryAuditEvidenceReference,
            true,
            true,
            true,
            true,
        );
        $retryOperation = CanonicalIdentifier::generate();

        try {
            ServiceProviderMigrationRetryLifecycle::planRetry(
                $retryOperation,
                $invalidFailurePlan,
                $this->migrationEvidence(
                    $retryOperation,
                    $failurePlan->organizationId,
                    $source,
                    $destination,
                    $failurePlan->expectedRelationshipVersion,
                ),
            );
            self::fail('Retry accepted an invalid prior failure evidence reference.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration retry is not eligible.', $exception->getMessage());
        }
    }

    public function test_same_operation_or_stale_and_incomplete_evidence_cannot_plan_retry(): void
    {
        [$failurePlan, $source, $destination] = $this->failurePlan();

        try {
            ServiceProviderMigrationRetryLifecycle::planRetry(
                $failurePlan->attemptId,
                $failurePlan,
                $this->migrationEvidence(
                    $failurePlan->attemptId,
                    $failurePlan->organizationId,
                    $source,
                    $destination,
                    $failurePlan->expectedRelationshipVersion,
                ),
            );
            self::fail('Prior failed operation was reused as the retry operation.');
        } catch (InvalidArgumentException $exception) {
            self::assertSame('Service Provider migration retry is not eligible.', $exception->getMessage());
        }

        $retryOperation = CanonicalIdentifier::generate();
        foreach ([
            $this->migrationEvidence(
                CanonicalIdentifier::generate(),
                $failurePlan->organizationId,
                $source,
                $destination,
                $failurePlan->expectedRelationshipVersion,
            ),
            $this->migrationEvidence(
                $retryOperation,
                $failurePlan->organizationId,
                $source,
                $destination,
                $failurePlan->expectedRelationshipVersion + 1,
            ),
            $this->migrationEvidence(
                $retryOperation,
                $failurePlan->organizationId,
                $source,
                $destination,
                $failurePlan->expectedRelationshipVersion,
                false,
            ),
        ] as $evidence) {
            try {
                ServiceProviderMigrationRetryLifecycle::planRetry($retryOperation, $failurePlan, $evidence);
                self::fail('Stale or incomplete migration continuity evidence was accepted for retry.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Service Provider migration is not eligible.', $exception->getMessage());
            }
        }
    }

    /** @return array{ServiceProviderMigrationFailureRecoveryPlan, CanonicalIdentifier, CanonicalIdentifier} */
    private function failurePlan(): array
    {
        $attempt = CanonicalIdentifier::generate();
        $organization = CanonicalIdentifier::generate();
        $source = CanonicalIdentifier::generate();
        $destination = CanonicalIdentifier::generate();
        $version = 3;
        $failureEvidence = new ServiceProviderMigrationFailureEvidence(
            $attempt, $organization, $source, $destination, $version, $version, $source,
            true, true, true, false, 'evidence:migration-failure-1', 'audit:migration-failure-1',
        );
        $plan = ServiceProviderMigrationFailureLifecycle::preservePriorState(
            $attempt, $organization, $source, $destination, $version, $failureEvidence,
        );

        return [$plan, $source, $destination];
    }

    private function migrationEvidence(
        CanonicalIdentifier $operation,
        CanonicalIdentifier $organization,
        CanonicalIdentifier $source,
        CanonicalIdentifier $destination,
        int $version,
        bool $continuity = true,
    ): ServiceProviderMigrationEvidence {
        return new ServiceProviderMigrationEvidence(
            $operation,
            $organization,
            $source,
            $destination,
            $version,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            $continuity,
            'migration:retry-continuity-evidence-1',
            'audit:migration-retry-1',
        );
    }
}
