<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Domain\DataGovernance\RetentionPolicyVersionEvidence;
use App\Domain\DataGovernance\RetentionPolicyVersionLifecycle;
use App\Domain\DataGovernance\RetentionPolicyVersionState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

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
            $this->evidence(
                $versionId, RetentionPolicyVersionState::Draft, RetentionPolicyVersionState::Published,
                true, true, true, true,
            ),
        );

        self::assertSame($versionId->value, $plan->versionId->value);
        self::assertSame(RetentionPolicyVersionState::Draft, $plan->from);
        self::assertSame(RetentionPolicyVersionState::Published, $plan->to);
    }

    #[Test]
    public function a_draft_version_can_be_discarded_without_becoming_effective(): void
    {
        $versionId = CanonicalIdentifier::generate();
        $plan = RetentionPolicyVersionLifecycle::planTransition(
            $versionId,
            RetentionPolicyVersionState::Draft,
            RetentionPolicyVersionState::Discarded,
            $this->evidence(
                $versionId, RetentionPolicyVersionState::Draft, RetentionPolicyVersionState::Discarded, true,
            ),
        );

        self::assertSame(RetentionPolicyVersionState::Discarded, $plan->to);
    }

    #[Test]
    public function unverified_publication_and_terminal_reopening_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $versionId = CanonicalIdentifier::generate();
        RetentionPolicyVersionLifecycle::planTransition(
            $versionId,
            RetentionPolicyVersionState::Draft,
            RetentionPolicyVersionState::Published,
            $this->evidence(
                $versionId, RetentionPolicyVersionState::Draft, RetentionPolicyVersionState::Published,
                true, true, null, true,
            ),
        );
    }

    #[Test]
    public function published_and_discarded_versions_have_no_outgoing_transition(): void
    {
        foreach ([RetentionPolicyVersionState::Published, RetentionPolicyVersionState::Discarded] as $state) {
            try {
                $versionId = CanonicalIdentifier::generate();
                $to = RetentionPolicyVersionState::Draft;
                RetentionPolicyVersionLifecycle::planTransition(
                    $versionId,
                    $state,
                    $to,
                    $this->evidence($versionId, $state, $to, true),
                );
                self::fail('Terminal policy versions cannot transition.');
            } catch (InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    private function evidence(
        CanonicalIdentifier $versionId,
        RetentionPolicyVersionState $from,
        RetentionPolicyVersionState $to,
        ?bool $authorized,
        ?bool $semanticValidationComplete = null,
        ?bool $impactReviewed = null,
        ?bool $parentEligible = null,
    ): RetentionPolicyVersionEvidence {
        return new RetentionPolicyVersionEvidence(
            $versionId,
            'context:retention-policy',
            'actor:owner-1',
            new DateTimeImmutable('2026-01-04T00:00:00Z'),
            'reason:policy-version-transition',
            CanonicalIdentifier::generate(),
            'approval:policy-version-transition',
            'audit:policy-version-transition',
            $from,
            $to,
            $authorized,
            $semanticValidationComplete,
            $impactReviewed,
            $parentEligible,
        );
    }
}
