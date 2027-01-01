<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/**
 * Plans the two terminal transitions of an immutable retention-policy version.
 *
 * Group 13: 13.04.R13-R16; 13.11.R03-R09.
 */
final class RetentionPolicyVersionLifecycle
{
    public static function planTransition(
        CanonicalIdentifier $versionId,
        RetentionPolicyVersionState $from,
        RetentionPolicyVersionState $to,
        RetentionPolicyVersionEvidence $evidence,
    ): RetentionPolicyVersionTransitionPlan {
        if ($from !== RetentionPolicyVersionState::Draft
            || ! $evidence->appliesTo($versionId, $from, $to)
            || $evidence->authorized !== true) {
            throw new InvalidArgumentException('Retention policy version transition is not eligible.');
        }

        if ($to === RetentionPolicyVersionState::Published
            && ($evidence->semanticValidationComplete !== true
                || $evidence->impactReviewed !== true
                || $evidence->parentEligible !== true)) {
            throw new InvalidArgumentException('Retention policy version transition is not eligible.');
        }

        if (! in_array($to, [RetentionPolicyVersionState::Published, RetentionPolicyVersionState::Discarded], true)) {
            throw new InvalidArgumentException('Retention policy version transition is not eligible.');
        }

        return new RetentionPolicyVersionTransitionPlan(
            $versionId,
            $from,
            $to,
            $evidence->contextReference,
            $evidence->actorReference,
            $evidence->transitionedAt,
            $evidence->reasonReference,
            $evidence->correlationId,
            $evidence->authorizationEvidenceReference,
            $evidence->mandatoryAuditEvidenceReference,
        );
    }
}
