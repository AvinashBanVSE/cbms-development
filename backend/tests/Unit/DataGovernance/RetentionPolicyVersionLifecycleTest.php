<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RetentionPolicyVersionEvidence;
use App\Domain\DataGovernance\RetentionPolicyVersionLifecycle;
use App\Domain\DataGovernance\RetentionPolicyVersionState;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyVersionLifecycleTest extends TestCase
{
    #[Test]
    public function a_draft_version_can_be_published_after_all_bound_reviews(): void
    {
        $versionId = CanonicalIdentifier::generate();
        $plan = RetentionPolicyVersionLifecycle::planTransition(
            $versionId,
            RetentionPolicyVersionState::Draft,
            RetentionPolicyVersionState::Published,
            $this->evidence(true, true, true, true),
        );

        self::assertSame($versionId->value, $plan->versionId->value);
        self::assertSame(RetentionPolicyVersionState::Draft, $plan->from);
        self::assertSame(RetentionPolicyVersionState::Published, $plan->to);
    }

    #[Test]
    public function a_draft_version_can_be_discarded_without_becoming_effective(): void
    {
        $plan = RetentionPolicyVersionLifecycle::planTransition(
            CanonicalIdentifier::generate(),
            RetentionPolicyVersionState::Draft,
            RetentionPolicyVersionState::Discarded,
            $this->evidence(true),
        );

        self::assertSame(RetentionPolicyVersionState::Discarded, $plan->to);
    }

    #[Test]
    public function unverified_publication_and_terminal_reopening_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RetentionPolicyVersionLifecycle::planTransition(
            CanonicalIdentifier::generate(),
            RetentionPolicyVersionState::Draft,
            RetentionPolicyVersionState::Published,
            $this->evidence(true, true, null, true),
        );
    }

    #[Test]
    public function published_and_discarded_versions_have_no_outgoing_transition(): void
    {
        foreach ([RetentionPolicyVersionState::Published, RetentionPolicyVersionState::Discarded] as $state) {
            try {
                RetentionPolicyVersionLifecycle::planTransition(
                    CanonicalIdentifier::generate(),
                    $state,
                    RetentionPolicyVersionState::Draft,
                    $this->evidence(true),
                );
                self::fail('Terminal policy versions cannot transition.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function evidence(
        ?bool $authorized,
        ?bool $semanticValidationComplete = null,
        ?bool $impactReviewed = null,
        ?bool $parentEligible = null,
    ): RetentionPolicyVersionEvidence {
        return new RetentionPolicyVersionEvidence(
            $authorized,
            $semanticValidationComplete,
            $impactReviewed,
            $parentEligible,
        );
    }
}
