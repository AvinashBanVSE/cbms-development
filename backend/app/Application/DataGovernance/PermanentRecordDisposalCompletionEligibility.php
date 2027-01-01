<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\DisposalCopyOutcomeEvidence;
use App\Domain\DataGovernance\DisposalOutcome;

/** Read-only R21 completion check against the exact selected copy inventory. */
final class PermanentRecordDisposalCompletionEligibility
{
    /** @param list<DisposalCopyOutcomeEvidence> $latestCopyOutcomes */
    public static function fullyVerified(
        PermanentRecordDisposalPlan $plan,
        array $latestCopyOutcomes,
    ): bool {
        if (count($latestCopyOutcomes) !== count($plan->copyInventoryReferences)) {
            return false;
        }

        $byCopyReference = [];
        foreach ($latestCopyOutcomes as $outcome) {
            if ($outcome->operationId->value !== $plan->operationId->value
                || $outcome->targetReference !== $plan->targetReference
                || $outcome->selectedTargetVersion !== $plan->expectedTargetVersion
                || $outcome->outcome !== DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE
                || isset($byCopyReference[$outcome->copyReference])) {
                return false;
            }
            $byCopyReference[$outcome->copyReference] = true;
        }

        foreach ($plan->copyInventoryReferences as $copyReference) {
            if (! isset($byCopyReference[$copyReference])) {
                return false;
            }
        }

        return true;
    }
}
