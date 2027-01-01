<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RetentionPolicyDefinitionEvidence;
use App\Domain\DataGovernance\RetentionPolicyDefinitionLifecycle;
use App\Domain\DataGovernance\RetentionPolicyDefinitionState;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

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
            $this->evidence(effectivePublishedVersionEligible: true, activationValidated: true),
        );

        self::assertSame($definitionId->value, $plan->definitionId->value);
        self::assertSame(3, $plan->expectedVersion);
        self::assertSame(RetentionPolicyDefinitionState::Active, $plan->to);
    }

    #[Test]
    public function active_policy_inactivation_requires_impact_review_and_governed_dependents(): void
    {
        $plan = RetentionPolicyDefinitionLifecycle::planTransition(
            CanonicalIdentifier::generate(),
            4,
            RetentionPolicyDefinitionState::Active,
            RetentionPolicyDefinitionState::Inactive,
            $this->evidence(impactReviewed: true, dependentTypesGoverned: true),
        );

        self::assertSame(RetentionPolicyDefinitionState::Inactive, $plan->to);
    }

    #[Test]
    public function policy_archival_requires_authorized_retirement_and_existing_protection(): void
    {
        $plan = RetentionPolicyDefinitionLifecycle::planTransition(
            CanonicalIdentifier::generate(),
            2,
            RetentionPolicyDefinitionState::Active,
            RetentionPolicyDefinitionState::Archived,
            $this->evidence(retirementAuthorized: true),
        );

        self::assertSame(RetentionPolicyDefinitionState::Archived, $plan->to);
    }

    #[Test]
    public function missing_prerequisites_and_terminal_or_unsupported_transitions_fail_closed(): void
    {
        $cases = [
            [RetentionPolicyDefinitionState::Draft, RetentionPolicyDefinitionState::Active, $this->evidence()],
            [RetentionPolicyDefinitionState::Active, RetentionPolicyDefinitionState::Inactive, $this->evidence()],
            [RetentionPolicyDefinitionState::Inactive, RetentionPolicyDefinitionState::Active, $this->evidence()],
            [RetentionPolicyDefinitionState::Draft, RetentionPolicyDefinitionState::Archived, $this->evidence()],
            [RetentionPolicyDefinitionState::Archived, RetentionPolicyDefinitionState::Active, $this->evidence()],
            [RetentionPolicyDefinitionState::Active, RetentionPolicyDefinitionState::Active, $this->evidence()],
        ];

        foreach ($cases as [$from, $to, $evidence]) {
            try {
                RetentionPolicyDefinitionLifecycle::planTransition(
                    CanonicalIdentifier::generate(),
                    1,
                    $from,
                    $to,
                    $evidence,
                );
                self::fail('Unsupported or incomplete policy transition must be rejected.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function evidence(
        ?bool $existingProtectionMaintained = true,
        ?bool $effectivePublishedVersionEligible = null,
        ?bool $activationValidated = null,
        ?bool $impactReviewed = null,
        ?bool $dependentTypesGoverned = null,
        ?bool $retirementAuthorized = null,
    ): RetentionPolicyDefinitionEvidence {
        return new RetentionPolicyDefinitionEvidence(
            $existingProtectionMaintained,
            $effectivePublishedVersionEligible,
            $activationValidated,
            $impactReviewed,
            $dependentTypesGoverned,
            $retirementAuthorized,
        );
    }
}
