<?php

declare(strict_types=1);

namespace App\Application\DataGovernance;

use App\Domain\DataGovernance\ControlledGovernanceWork;
use App\Domain\DataGovernance\CustomerExportManifest;
use App\Domain\DataGovernance\CustomerExportRequestPlan;
use App\Domain\DataGovernance\GovernanceWorkKind;
use InvalidArgumentException;

/** Allows only a verified, complete manifest for the exact registered export selection. */
final class CustomerExportManifestWorkBinding
{
    public static function assertCompletes(
        ControlledGovernanceWork $work,
        CustomerExportRequestPlan $request,
        CustomerExportManifest $manifest,
    ): void {
        $requiredReferences = [
            'schema:'.$request->schemaVersion,
            'scope:'.hash('sha256', $request->scopeReference),
            'selection:'.$request->selectionFingerprint,
            'request_authority:'.$request->authorityEvidenceReference,
            'request_audit:'.$request->auditEvidenceReference,
        ];

        if ($work->kind !== GovernanceWorkKind::ScopedExport
            || $work->logicalOperationId->value !== $request->operationId->value
            || $work->authorityEvidenceReference !== $request->authorityEvidenceReference
            || $work->sourceScope->key() !== $request->scopeReference
            || $work->targetScope !== null
            || $work->sourceCutoff != $request->sourceCutoff
            || ! hash_equals($work->selectionFingerprint, $request->selectionFingerprint)
            || ! $manifest->correspondsToRequest($request)
            || ! $manifest->isVerified()
            || ! $manifest->isCompleteForAuthorizedScope()
            || array_diff($requiredReferences, $work->versionReferences) !== []) {
            throw new InvalidArgumentException('Customer export manifest cannot complete unrelated or incomplete work.');
        }
    }
}
