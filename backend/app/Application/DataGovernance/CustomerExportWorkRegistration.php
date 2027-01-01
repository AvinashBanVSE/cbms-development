<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\CustomerExportRequestPlan;
use App\Domain\DataGovernance\GovernanceWorkKind;
use App\Domain\DataGovernance\GovernanceWorkScope;
use App\Shared\Identity\CanonicalIdentifier;
use InvalidArgumentException;

/** Registers an eligible export request with shared Pending work; it creates no package. */
final class CustomerExportWorkRegistration
{
    public static function preparePending(
        CanonicalIdentifier $workId,
        CustomerExportRequestPlan $plan,
        GovernanceWorkScope $sourceScope,
        string $authorityEvidenceReference,
    ): ControlledGovernanceWork {
        if ($sourceScope->key() !== $plan->scopeReference
            || $authorityEvidenceReference !== $plan->authorityEvidenceReference) {
            throw new InvalidArgumentException('Customer export work registration is unavailable.');
        }

        return new ControlledGovernanceWork(
            $workId,
            $plan->operationId,
            GovernanceWorkKind::ScopedExport,
            $sourceScope,
            null,
            $plan->selectionFingerprint,
            $authorityEvidenceReference,
            [
                'schema:'.$plan->schemaVersion,
                'scope:'.hash('sha256', $plan->scopeReference),
                'selection:'.$plan->selectionFingerprint,
                'request_authority:'.$plan->authorityEvidenceReference,
                'request_audit:'.$plan->auditEvidenceReference,
            ],
            $plan->sourceCutoff,
            null,
            null,
        );
    }
}
