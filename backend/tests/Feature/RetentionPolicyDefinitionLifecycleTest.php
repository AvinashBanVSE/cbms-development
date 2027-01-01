<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\DataGovernance\RetentionPolicyDefinitionEvidence;
use App\Domain\DataGovernance\RetentionPolicyDefinitionLifecycle;
use App\Domain\DataGovernance\RetentionPolicyDefinitionState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class RetentionPolicyDefinitionLifecycleTest extends TestCase
{
    #[Test]
    public function activation_requires_an_eligible_published_version_and_validated_protection(): void
    {
        $definitionId = CanonicalIdentifier::generate();
        $plan = RetentionPolicyDefinitionLifecycle::planTransition(
            $definitionId,
            3,
            RetentionPolicyDefinitionState::Draft,
            RetentionPolicyDefinitionState::Active,
            $this->evidence(
                $definitionId, 3, RetentionPolicyDefinitionState::Draft, RetentionPolicyDefinitionState::Active,
                effectivePublishedVersionEligible: true, activationValidated: true,
            ),
        );

        self::assertSame($definitionId->value, $plan->definitionId->value);
        self::assertSame(3, $plan->expectedVersion);
        self::assertSame(RetentionPolicyDefinitionState::Active, $plan->to);
    }

    #[Test]
    public function active_policy_inactivation_requires_impact_review_and_governed_dependents(): void
    {
        $definitionId = CanonicalIdentifier::generate();
        $plan = RetentionPolicyDefinitionLifecycle::planTransition(
            $definitionId,
            4,
            RetentionPolicyDefinitionState::Active,
            RetentionPolicyDefinitionState::Inactive,
            $this->evidence(
                $definitionId, 4, RetentionPolicyDefinitionState::Active, RetentionPolicyDefinitionState::Inactive,
                impactReviewed: true, dependentTypesGoverned: true,
            ),
        );

        self::assertSame(RetentionPolicyDefinitionState::Inactive, $plan->to);
    }

    #[Test]
    public function policy_archival_requires_authorized_retirement_and_existing_protection(): void
    {
        $definitionId = CanonicalIdentifier::generate();
        $plan = RetentionPolicyDefinitionLifecycle::planTransition(
            $definitionId,
            2,
            RetentionPolicyDefinitionState::Active,
            RetentionPolicyDefinitionState::Archived,
            $this->evidence(
                $definitionId, 2, RetentionPolicyDefinitionState::Active,
                RetentionPolicyDefinitionState::Archived, retirementAuthorized: true,
            ),
        );

        self::assertSame(RetentionPolicyDefinitionState::Archived, $plan->to);
    }

    #[Test]
    public function missing_prerequisites_and_terminal_or_unsupported_transitions_fail_closed(): void
    {
        $cases = [
            [RetentionPolicyDefinitionState::Draft, RetentionPolicyDefinitionState::Active],
            [RetentionPolicyDefinitionState::Active, RetentionPolicyDefinitionState::Inactive],
            [RetentionPolicyDefinitionState::Inactive, RetentionPolicyDefinitionState::Active],
            [RetentionPolicyDefinitionState::Draft, RetentionPolicyDefinitionState::Archived],
            [RetentionPolicyDefinitionState::Archived, RetentionPolicyDefinitionState::Active],
            [RetentionPolicyDefinitionState::Active, RetentionPolicyDefinitionState::Active],
        ];

        foreach ($cases as [$from, $to]) {
            $definitionId = CanonicalIdentifier::generate();
            try {
                RetentionPolicyDefinitionLifecycle::planTransition(
                    $definitionId,
                    1,
                    $from,
                    $to,
                    $this->evidence($definitionId, 1, $from, $to),
                );
                self::fail('Unsupported or incomplete policy transition must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function evidence(
        CanonicalIdentifier $definitionId,
        int $version,
        RetentionPolicyDefinitionState $from,
        RetentionPolicyDefinitionState $to,
        ?bool $existingProtectionMaintained = true,
        ?bool $effectivePublishedVersionEligible = null,
        ?bool $activationValidated = null,
        ?bool $impactReviewed = null,
        ?bool $dependentTypesGoverned = null,
        ?bool $retirementAuthorized = null,
    ): RetentionPolicyDefinitionEvidence {
        return new RetentionPolicyDefinitionEvidence(
            $definitionId,
            $version,
            'context:retention-policy',
            'actor:owner-1',
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
            'reason:policy-definition-transition',
            CanonicalIdentifier::generate(),
            'approval:policy-definition-transition',
            'audit:policy-definition-transition',
            $from,
            $to,
            $existingProtectionMaintained,
            $effectivePublishedVersionEligible,
            $activationValidated,
            $impactReviewed,
            $dependentTypesGoverned,
            $retirementAuthorized,
        );
    }
}
