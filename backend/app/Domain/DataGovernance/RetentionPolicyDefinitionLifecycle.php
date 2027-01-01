<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/**
 * Plans only the approved retention-policy definition transitions. Publication and
 * effective-version selection are independent and never schedule disposal.
 *
 * Group 13: 13.04.R13-R17; 13.11.R03-R09.
 */
final class RetentionPolicyDefinitionLifecycle
{
    public static function planTransition(
        CanonicalIdentifier $definitionId,
        int $expectedVersion,
        RetentionPolicyDefinitionState $from,
        RetentionPolicyDefinitionState $to,
        RetentionPolicyDefinitionEvidence $evidence,
    ): RetentionPolicyDefinitionTransitionPlan {
        if ($expectedVersion < 1 || $expectedVersion === PHP_INT_MAX || ! self::allowed($from, $to)
            || ! $evidence->appliesTo($definitionId, $expectedVersion, $from, $to)
            || $evidence->existingProtectionMaintained !== true) {
            throw new InvalidArgumentException('Retention policy definition transition is not eligible.');
        }

        if (in_array([$from, $to], [
            [RetentionPolicyDefinitionState::Draft, RetentionPolicyDefinitionState::Active],
            [RetentionPolicyDefinitionState::Inactive, RetentionPolicyDefinitionState::Active],
        ], true) && ($evidence->effectivePublishedVersionEligible !== true
            || $evidence->activationValidated !== true)) {
            throw new InvalidArgumentException('Retention policy definition transition is not eligible.');
        }

        if ($from === RetentionPolicyDefinitionState::Active
            && in_array($to, [RetentionPolicyDefinitionState::Inactive, RetentionPolicyDefinitionState::Archived], true)
            && ($evidence->impactReviewed !== true || $evidence->dependentTypesGoverned !== true)) {
            throw new InvalidArgumentException('Retention policy definition transition is not eligible.');
        }

        if ($to === RetentionPolicyDefinitionState::Archived && $evidence->retirementAuthorized !== true) {
            throw new InvalidArgumentException('Retention policy definition transition is not eligible.');
        }

        return new RetentionPolicyDefinitionTransitionPlan(
            $definitionId,
            $expectedVersion,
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

    private static function allowed(RetentionPolicyDefinitionState $from, RetentionPolicyDefinitionState $to): bool
    {
        return match ($from) {
            RetentionPolicyDefinitionState::Draft => in_array($to, [
                RetentionPolicyDefinitionState::Active,
                RetentionPolicyDefinitionState::Archived,
            ], true),
            RetentionPolicyDefinitionState::Active => in_array($to, [
                RetentionPolicyDefinitionState::Inactive,
                RetentionPolicyDefinitionState::Archived,
            ], true),
            RetentionPolicyDefinitionState::Inactive => in_array($to, [
                RetentionPolicyDefinitionState::Active,
                RetentionPolicyDefinitionState::Archived,
            ], true),
            RetentionPolicyDefinitionState::Archived => false,
        };
    }
}
