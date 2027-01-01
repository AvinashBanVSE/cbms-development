<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Plans only the two terminal transitions of a record-type contract version. */
final class RecordTypeContractVersionLifecycle
{
    public static function planTransition(
        CanonicalIdentifier $versionId,
        RecordTypeContractVersionState $from,
        RecordTypeContractVersionState $to,
        RecordTypeContractVersionEvidence $evidence,
    ): RecordTypeContractVersionTransitionPlan {
        if ($from !== RecordTypeContractVersionState::Draft
            || ! in_array($to, [RecordTypeContractVersionState::Published, RecordTypeContractVersionState::Discarded], true)
            || ! $evidence->appliesTo($versionId, $from, $to)
            || $evidence->authorized !== true) {
            throw new InvalidArgumentException('Record type contract version transition is not eligible.');
        }

        if ($to === RecordTypeContractVersionState::Published
            && ($evidence->semanticValidationComplete !== true
                || $evidence->impactCompatibilityReviewed !== true
                || $evidence->parentEligible !== true)) {
            throw new InvalidArgumentException('Record type contract version transition is not eligible.');
        }

        return new RecordTypeContractVersionTransitionPlan(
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
