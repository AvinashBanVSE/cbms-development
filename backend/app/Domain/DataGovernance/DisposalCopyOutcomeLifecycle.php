<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

/** Append-only per-copy outcome chain; no retry or deletion is performed here. */
final class DisposalCopyOutcomeLifecycle
{
    public static function canRecordAfter(
        ?DisposalCopyOutcomeEvidence $previous,
        DisposalCopyOutcomeEvidence $next,
    ): bool {
        if ($previous === null) {
            return $next->predecessorOutcomeFingerprint === null
                && $next->reconciliationEvidenceReference === null;
        }
        if ($previous->outcome === DisposalOutcome::VERIFIED_DISPOSED_WITHIN_DEFINED_SCOPE
            || $previous->operationId->value !== $next->operationId->value
            || $previous->targetReference !== $next->targetReference
            || $previous->selectedTargetVersion !== $next->selectedTargetVersion
            || $previous->copyReference !== $next->copyReference
            || $next->predecessorOutcomeFingerprint === null
            || ! hash_equals($previous->fingerprint(), $next->predecessorOutcomeFingerprint)) {
            return false;
        }
        if ($previous->outcome === DisposalOutcome::AWAITING_EXTERNAL_VERIFICATION
            && $next->reconciliationEvidenceReference === null) {
            return false;
        }

        return true;
    }
}
