<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RecordTypeDefinitionEvidence;
use App\Domain\DataGovernance\RecordTypeDefinitionLifecycle;
use App\Domain\DataGovernance\RecordTypeDefinitionState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class RecordTypeDefinitionLifecycleTest extends TestCase
{
    public function test_activation_requires_published_contract_applicability_and_independent_dependencies(): void
    {
        $id = CanonicalIdentifier::generate();
        $plan = RecordTypeDefinitionLifecycle::planTransition(
            $id,
            4,
            RecordTypeDefinitionState::Draft,
            RecordTypeDefinitionState::Active,
            $this->evidence($id, 4, RecordTypeDefinitionState::Draft, RecordTypeDefinitionState::Active,
                effectivePublishedVersionEligible: true, applicabilityValidated: true,
                policySecurityDependenciesSatisfied: true),
        );

        self::assertSame($id, $plan->definitionId);
        self::assertSame(4, $plan->expectedVersion);
        self::assertSame('actor:owner-1', $plan->actorReference);
        self::assertSame('reason:record-type-transition', $plan->reasonReference);
        self::assertSame('audit:record-type-transition', $plan->mandatoryAuditEvidenceReference);
    }

    public function test_active_inactivation_requires_impact_review_and_governed_dependencies(): void
    {
        $id = CanonicalIdentifier::generate();
        $plan = RecordTypeDefinitionLifecycle::planTransition(
            $id,
            2,
            RecordTypeDefinitionState::Active,
            RecordTypeDefinitionState::Inactive,
            $this->evidence($id, 2, RecordTypeDefinitionState::Active, RecordTypeDefinitionState::Inactive,
                impactReviewed: true, dependentTypesGoverned: true),
        );

        self::assertSame(RecordTypeDefinitionState::Inactive, $plan->to);
    }

    public function test_each_definition_state_allows_only_its_registered_outgoing_transitions(): void
    {
        $allowed = [
            [RecordTypeDefinitionState::Draft, RecordTypeDefinitionState::Active],
            [RecordTypeDefinitionState::Draft, RecordTypeDefinitionState::Archived],
            [RecordTypeDefinitionState::Active, RecordTypeDefinitionState::Inactive],
            [RecordTypeDefinitionState::Active, RecordTypeDefinitionState::Archived],
            [RecordTypeDefinitionState::Inactive, RecordTypeDefinitionState::Active],
            [RecordTypeDefinitionState::Inactive, RecordTypeDefinitionState::Archived],
        ];

        foreach ($allowed as [$from, $to]) {
            $id = CanonicalIdentifier::generate();
            $evidence = $this->evidence(
                $id, 1, $from, $to,
                effectivePublishedVersionEligible: true,
                applicabilityValidated: true,
                policySecurityDependenciesSatisfied: true,
                impactReviewed: true,
                dependentTypesGoverned: true,
                retirementAuthorized: true,
            );
            self::assertSame($to, RecordTypeDefinitionLifecycle::planTransition($id, 1, $from, $to, $evidence)->to);
        }

        foreach ([
            [RecordTypeDefinitionState::Active, RecordTypeDefinitionState::Draft],
            [RecordTypeDefinitionState::Inactive, RecordTypeDefinitionState::Draft],
            [RecordTypeDefinitionState::Archived, RecordTypeDefinitionState::Active],
            [RecordTypeDefinitionState::Active, RecordTypeDefinitionState::Active],
        ] as [$from, $to]) {
            $id = CanonicalIdentifier::generate();
            try {
                RecordTypeDefinitionLifecycle::planTransition(
                    $id, 1, $from, $to, $this->evidence($id, 1, $from, $to, retirementAuthorized: true),
                );
                self::fail('Unsupported record-type definition transition was accepted.');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('Record type definition transition is not eligible.', $exception->getMessage());
            }
        }
    }

    private function evidence(
        CanonicalIdentifier $id,
        int $version,
        RecordTypeDefinitionState $from,
        RecordTypeDefinitionState $to,
        ?bool $authorized = true,
        ?bool $effectivePublishedVersionEligible = null,
        ?bool $applicabilityValidated = null,
        ?bool $policySecurityDependenciesSatisfied = null,
        ?bool $impactReviewed = null,
        ?bool $dependentTypesGoverned = null,
        ?bool $retirementAuthorized = null,
        ?bool $existingProtectionMaintained = true,
    ): RecordTypeDefinitionEvidence {
        return new RecordTypeDefinitionEvidence(
            $id,
            $version,
            'context:record-types',
            'actor:owner-1',
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
            'reason:record-type-transition',
            CanonicalIdentifier::generate(),
            'approval:record-type-transition',
            'audit:record-type-transition',
            $from,
            $to,
            $authorized,
            $effectivePublishedVersionEligible,
            $applicabilityValidated,
            $policySecurityDependenciesSatisfied,
            $impactReviewed,
            $dependentTypesGoverned,
            $retirementAuthorized,
            $existingProtectionMaintained,
        );
    }
}
