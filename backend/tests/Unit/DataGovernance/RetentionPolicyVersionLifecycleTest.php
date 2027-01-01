<?php

declare(strict_types=1);

namespace Tests\Unit\DataGovernance;

use App\Domain\DataGovernance\RetentionPolicyVersionEvidence;
use App\Domain\DataGovernance\RetentionPolicyVersionLifecycle;
use App\Domain\DataGovernance\RetentionPolicyVersionState;
use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RetentionPolicyVersionLifecycleTest extends TestCase
{
    #[Test]
    public function a_draft_version_can_be_published_after_all_bound_reviews(): void
    {
        $versionId = CanonicalIdentifier::generate();
        $from = RetentionPolicyVersionState::Draft;
        $to = RetentionPolicyVersionState::Published;
        $plan = RetentionPolicyVersionLifecycle::planTransition(
            $versionId,
            $from,
            $to,
            $this->evidence($versionId, $from, $to, true, true, true, true),
        );

        self::assertSame($versionId->value, $plan->versionId->value);
        self::assertSame(RetentionPolicyVersionState::Draft, $plan->from);
        self::assertSame(RetentionPolicyVersionState::Published, $plan->to);
        self::assertSame('context:retention-policy', $plan->contextReference);
        self::assertSame('actor:owner-1', $plan->actorReference);
        self::assertSame('2026-01-04T00:00:00+00:00', $plan->transitionedAt->format(DATE_ATOM));
        self::assertSame('reason:policy-version-transition', $plan->reasonReference);
        self::assertSame('approval:policy-version-transition', $plan->authorizationEvidenceReference);
        self::assertSame('audit:policy-version-transition', $plan->mandatoryAuditEvidenceReference);
    }

    #[Test]
    public function a_draft_version_can_be_discarded_without_becoming_effective(): void
    {
        $versionId = CanonicalIdentifier::generate();
        $from = RetentionPolicyVersionState::Draft;
        $to = RetentionPolicyVersionState::Discarded;
        $plan = RetentionPolicyVersionLifecycle::planTransition(
            $versionId,
            $from,
            $to,
            $this->evidence($versionId, $from, $to, true),
        );

        self::assertSame(RetentionPolicyVersionState::Discarded, $plan->to);
    }

    #[Test]
    public function unverified_publication_and_terminal_reopening_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        RetentionPolicyVersionLifecycle::planTransition(
            $versionId = CanonicalIdentifier::generate(),
            RetentionPolicyVersionState::Draft,
            RetentionPolicyVersionState::Published,
            $this->evidence(
                $versionId,
                RetentionPolicyVersionState::Draft,
                RetentionPolicyVersionState::Published,
                true,
                true,
                null,
                true,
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

    #[Test]
    public function transition_evidence_cannot_be_reused_for_another_version_or_transition(): void
    {
        $versionId = CanonicalIdentifier::generate();
        $evidence = $this->evidence(
            $versionId,
            RetentionPolicyVersionState::Draft,
            RetentionPolicyVersionState::Published,
            true,
            true,
            true,
            true,
        );

        foreach ([
            [CanonicalIdentifier::generate(), RetentionPolicyVersionState::Draft, RetentionPolicyVersionState::Published],
            [$versionId, RetentionPolicyVersionState::Draft, RetentionPolicyVersionState::Discarded],
        ] as [$attemptVersion, $from, $to]) {
            try {
                RetentionPolicyVersionLifecycle::planTransition($attemptVersion, $from, $to, $evidence);
                self::fail('Retention version evidence for another transition was reused.');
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
