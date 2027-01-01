<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Plans the approved record-type definition transitions without registering or activating records. */
final class RecordTypeDefinitionLifecycle
{
    public static function planTransition(
        CanonicalIdentifier $definitionId,
        int $expectedVersion,
        RecordTypeDefinitionState $from,
        RecordTypeDefinitionState $to,
        RecordTypeDefinitionEvidence $evidence,
    ): RecordTypeDefinitionTransitionPlan {
        if ($expectedVersion < 1 || ! self::allowed($from, $to)
            || ! $evidence->appliesTo($definitionId, $expectedVersion, $from, $to)
            || $evidence->authorized !== true || $evidence->existingProtectionMaintained !== true) {
            throw new InvalidArgumentException('Record type definition transition is not eligible.');
        }

        if (in_array([$from, $to], [
            [RecordTypeDefinitionState::Draft, RecordTypeDefinitionState::Active],
            [RecordTypeDefinitionState::Inactive, RecordTypeDefinitionState::Active],
        ], true) && ($evidence->effectivePublishedVersionEligible !== true
            || $evidence->applicabilityValidated !== true
            || $evidence->policySecurityDependenciesSatisfied !== true)) {
            throw new InvalidArgumentException('Record type definition transition is not eligible.');
        }

        if ($from === RecordTypeDefinitionState::Active
            && $to === RecordTypeDefinitionState::Inactive
            && ($evidence->impactReviewed !== true || $evidence->dependentTypesGoverned !== true)) {
            throw new InvalidArgumentException('Record type definition transition is not eligible.');
        }

        if ($to === RecordTypeDefinitionState::Archived && $evidence->retirementAuthorized !== true) {
            throw new InvalidArgumentException('Record type definition transition is not eligible.');
        }

        return new RecordTypeDefinitionTransitionPlan(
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

    private static function allowed(RecordTypeDefinitionState $from, RecordTypeDefinitionState $to): bool
    {
        return match ($from) {
            RecordTypeDefinitionState::Draft => in_array($to, [
                RecordTypeDefinitionState::Active,
                RecordTypeDefinitionState::Archived,
            ], true),
            RecordTypeDefinitionState::Active => in_array($to, [
                RecordTypeDefinitionState::Inactive,
                RecordTypeDefinitionState::Archived,
            ], true),
            RecordTypeDefinitionState::Inactive => in_array($to, [
                RecordTypeDefinitionState::Active,
                RecordTypeDefinitionState::Archived,
            ], true),
            RecordTypeDefinitionState::Archived => false,
        };
    }
}
