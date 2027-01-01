<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\GovernanceWorkKind;

/** Confirms that refreshed eligible facts still match the immutable approved selection. */
final class PermanentRecordDisposalWorkRevalidation
{
    public static function matchesApprovedSelection(
        ControlledGovernanceWork $registeredWork,
        PermanentRecordDisposalPlan $revalidatedPlan,
        string $currentAuthorityEvidenceReference,
    ): bool {
        return $registeredWork->kind === GovernanceWorkKind::PermanentDisposal
            && $registeredWork->logicalOperationId->value === $revalidatedPlan->operationId->value
            && $registeredWork->sourceScope->key() === $revalidatedPlan->scope->key()
            && hash_equals($registeredWork->authorityEvidenceReference, $currentAuthorityEvidenceReference)
            && hash_equals($registeredWork->selectionFingerprint, $revalidatedPlan->selectionFingerprint());
    }
}
