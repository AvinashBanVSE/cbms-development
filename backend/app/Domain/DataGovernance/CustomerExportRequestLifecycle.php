<?php

declare(strict_types=1);

namespace App\Domain\DataGovernance;

use App\Shared\Identity\CanonicalIdentifier;
use DateTimeImmutable;
use InvalidArgumentException;

/** Group 13 13.06.R06-R10, R21 and 13.11.R12 exact export request boundary. */
final class CustomerExportRequestLifecycle
{
    /** @param list<mixed> $selectedTypeIds */
    public static function plan(
        CanonicalIdentifier $operationId,
        string $authorizedContext,
        string $scopeReference,
        string $schemaVersion,
        array $selectedTypeIds,
        DateTimeImmutable $sourceCutoff,
        CustomerExportRequestEvidence $evidence,
    ): CustomerExportRequestPlan {
        $selected = self::canonicalTypes($selectedTypeIds);
        if ($selected === null
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $authorizedContext) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{1,99}:[a-zA-Z0-9][a-zA-Z0-9_.:@-]{0,149}$/D', $scopeReference) !== 1
            || preg_match('/^[a-z][a-z0-9_.-]{0,49}$/D', $schemaVersion) !== 1) {
            throw new InvalidArgumentException('Customer export request is not eligible.');
        }

        $fingerprint = self::selectionFingerprint($authorizedContext, $scopeReference, $schemaVersion, $selected, $sourceCutoff);
        if (! $evidence->passesFor($operationId, $authorizedContext, $scopeReference, $schemaVersion, $fingerprint)) {
            throw new InvalidArgumentException('Customer export request is not eligible.');
        }
        $authorityEvidenceReference = $evidence->authorityEvidenceReference;
        $auditEvidenceReference = $evidence->auditEvidenceReference;
        if ($authorityEvidenceReference === null || $auditEvidenceReference === null) {
            throw new InvalidArgumentException('Customer export request is not eligible.');
        }

        return new CustomerExportRequestPlan(
            $operationId,
            $authorizedContext,
            $scopeReference,
            $schemaVersion,
            $selected,
            $sourceCutoff,
            $fingerprint,
            $authorityEvidenceReference,
            $auditEvidenceReference,
        );
    }

    /** @param list<string> $selectedTypeIds */
    public static function selectionFingerprint(
        string $authorizedContext,
        string $scopeReference,
        string $schemaVersion,
        array $selectedTypeIds,
        DateTimeImmutable $sourceCutoff,
    ): string {
        return hash('sha256', json_encode([
            $authorizedContext,
            $scopeReference,
            $schemaVersion,
            $selectedTypeIds,
            $sourceCutoff->format('Y-m-d\\TH:i:s.uP'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /** @param list<mixed> $selectedTypeIds
     * @return list<string>|null
     */
    private static function canonicalTypes(array $selectedTypeIds): ?array
    {
        if ($selectedTypeIds === []) {
            return null;
        }
        $selected = [];
        foreach ($selectedTypeIds as $typeId) {
            if (! is_string($typeId) || preg_match('/^[a-z][a-z0-9_.-]{1,99}$/D', $typeId) !== 1) {
                return null;
            }
            $selected[] = $typeId;
        }
        if (count($selected) !== count(array_unique($selected))) {
            return null;
        }
        sort($selected, SORT_STRING);

        return $selected;
    }
}
