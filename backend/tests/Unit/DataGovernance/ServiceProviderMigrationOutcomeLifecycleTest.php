<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\ServiceProviderMigrationOutcomeEvidence;
use App\Domain\DataGovernance\ServiceProviderMigrationOutcomeLifecycle;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class ServiceProviderMigrationOutcomeLifecycleTest extends TestCase
{
    public function test_exact_cutover_outcome_confirms_destination_and_continuity_evidence(): void
    {
        [$operation, $organization, $source, $destination, $version] = $this->identities();
        $evidence = $this->outcome($operation, $organization, $source, $destination, $version);

        $plan = ServiceProviderMigrationOutcomeLifecycle::confirmCutover(
            $operation, $organization, $source, $destination, $version, $evidence,
        );

        self::assertSame($operation, $plan->operationId);
        self::assertSame($organization, $plan->organizationId);
        self::assertSame($destination, $plan->destinationProviderId);
        self::assertSame($version + 1, $plan->actualRelationshipVersion);
        self::assertTrue($plan->destinationIsCurrentProvider);
        self::assertTrue($plan->formerProviderAccessIsFenced);
        self::assertTrue($plan->continuityEvidenceIsComplete);
        self::assertSame('evidence:migration-continuity-1', $plan->migrationContinuityEvidenceReference);
        self::assertSame('audit:migration-outcome-1', $plan->mandatoryAuditEvidenceReference);
    }

    public function test_uncertain_mismatched_or_incomplete_cutover_evidence_is_rejected(): void
    {
        [$operation, $organization, $source, $destination, $version] = $this->identities();
        foreach ([
            $this->outcome($operation, $organization, $source, $destination, $version, cutoverCommitted: null),
            $this->outcome($operation, $organization, $source, $destination, $version, formerAccessFenced: false),
            $this->outcome($operation, $organization, $source, $destination, $version, actualProvider: $source),
            $this->outcome($operation, $organization, $source, $destination, $version, actualVersion: $version),
            $this->outcome($operation, $organization, $source, $destination, $version, actualVersion: $version + 2),
            $this->outcome($operation, $organization, $source, $destination, $version, continuityVerified: false),
            $this->outcome(
                $operation, $organization, $source, $destination, $version,
                mandatoryAuditEvidenceReference: 'unsafe audit reference',
            ),
            $this->outcome(
                $operation, $organization, $source, $destination, $version,
                migrationContinuityEvidenceReference: 'unsafe continuity reference',
            ),
        ] as $evidence) {
            try {
                ServiceProviderMigrationOutcomeLifecycle::confirmCutover(
                    $operation, $organization, $source, $destination, $version, $evidence,
                );
                self::fail('Uncertain or incomplete provider migration outcome was confirmed.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Service Provider migration outcome is not confirmed.', $exception->getMessage());
            }
        }
    }

    public function test_outcome_evidence_cannot_be_reused_for_another_operation_or_provider_pair(): void
    {
        [$operation, $organization, $source, $destination, $version] = $this->identities();
        $evidence = $this->outcome($operation, $organization, $source, $destination, $version);

        foreach ([
            [CanonicalIdentifier::generate(), $organization, $source, $destination],
            [$operation, $organization, $destination, $source],
        ] as [$attempt, $targetOrganization, $targetSource, $targetDestination]) {
            try {
                ServiceProviderMigrationOutcomeLifecycle::confirmCutover(
                    $attempt, $targetOrganization, $targetSource, $targetDestination, $version, $evidence,
                );
                self::fail('Outcome evidence for another provider migration was reused.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Service Provider migration outcome is not confirmed.', $exception->getMessage());
            }
        }
    }

    /** @return array{CanonicalIdentifier, CanonicalIdentifier, CanonicalIdentifier, CanonicalIdentifier, int} */
    private function identities(): array
    {
        return [
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(),
            CanonicalIdentifier::generate(), CanonicalIdentifier::generate(), 4,
        ];
    }

    private function outcome(
        CanonicalIdentifier $operation,
        CanonicalIdentifier $organization,
        CanonicalIdentifier $source,
        CanonicalIdentifier $destination,
        int $version,
        ?bool $cutoverCommitted = true,
        ?bool $formerAccessFenced = true,
        ?CanonicalIdentifier $actualProvider = null,
        ?int $actualVersion = null,
        bool $continuityVerified = true,
        string $mandatoryAuditEvidenceReference = 'audit:migration-outcome-1',
        string $migrationContinuityEvidenceReference = 'evidence:migration-continuity-1',
    ): ServiceProviderMigrationOutcomeEvidence {
        return new ServiceProviderMigrationOutcomeEvidence(
            $operation,
            $organization,
            $source,
            $destination,
            $version,
            $migrationContinuityEvidenceReference,
            $actualVersion ?? $version + 1,
            $actualProvider ?? $destination,
            $cutoverCommitted,
            $formerAccessFenced,
            $continuityVerified,
            $continuityVerified,
            $continuityVerified,
            $continuityVerified,
            $continuityVerified,
            $continuityVerified,
            'evidence:migration-outcome-1',
            $mandatoryAuditEvidenceReference,
        );
    }
}
